<?php

declare( strict_types=1 );

namespace Inc\Services\Task;

use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Subject\PostTypeResolver;

/** Read-only inventory of static task files before enforcing a download policy. */
class TaskFileAccessAuditService {

	public function __construct(
		private readonly PostManager $posts,
		private readonly SubjectRepository $subjects,
		private readonly MediaManager $media,
		private readonly TaskBulkFileService $files,
		private readonly ContentUsageService $usage,
	) {}

	/** Includes archived subjects, drafts, the problem bank, and attachment references. */
	public function audit(): array {
		$types = array_merge( array( PostTypeResolver::problems() ), array_map(
			static fn( $subject ): string => PostTypeResolver::tasks( $subject->key ),
			$this->subjects->readAll()
		) );
		$base = rtrim( str_replace( '\\', '/', (string) ( wp_get_upload_dir()['basedir'] ?? '' ) ), '/' );
		$result = array( 'tasks_scanned' => 0, 'public_refs' => 0, 'restricted_refs' => 0, 'restricted_files' => array(), 'unresolved_refs' => array() );
		$local = array();
		foreach ( array_unique( $types ) as $type ) {
			for ( $page = 1; ; ++$page ) {
				$rows = $this->posts->query( $type, array(
					'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future', 'fs_archived', 'trash' ),
					'posts_per_page' => 200, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC',
					'no_found_rows' => true, 'suppress_filters' => true,
				) )['posts'];
				foreach ( $rows as $post ) {
					++$result['tasks_scanned'];
					$public = PostTypeResolver::isTaskPostType( $post->post_type ) && 'publish' === $post->post_status && empty( $post->post_password );
					$meta = $this->posts->taskMeta( $post->ID );
					$urls = array_intersect_key( $meta, array_flip( TaskBulkFileService::KEYS ) );
					foreach ( (array) ( $meta['task_materials']['attachment_ids'] ?? array() ) as $id ) {
						$urls[ 'attachment:' . (int) $id ] = $this->media->url( (int) $id );
					}
					foreach ( $urls as $field => $url ) {
						$ref = array( 'task_id' => (int) $post->ID, 'field' => $field, 'status' => $post->post_status, 'public_trainer' => $public );
						if ( ! is_string( $url ) || '' === $url ) {
							if ( str_starts_with( $field, 'attachment:' ) ) {
								$result['unresolved_refs'][] = $ref + array( 'reason' => 'missing_attachment' );
							}
							continue;
						}
						++$result[ $public ? 'public_refs' : 'restricted_refs' ];
						$path = $this->files->inspectLocalUrl( $url );
						if ( null === $path || '' === $base ) {
							$result['unresolved_refs'][] = $ref + array( 'reason' => null === $this->files->urlToPath( $url ) ? 'external_or_unsupported' : 'missing_or_unsafe' );
							continue;
						}
						$path = str_replace( '\\', '/', $path );
						if ( ! str_starts_with( $path, $base . '/' ) ) {
							$result['unresolved_refs'][] = $ref + array( 'reason' => 'missing_or_unsafe' );
							continue;
						}
						$relative = substr( $path, strlen( $base ) + 1 );
						$local[ $relative ][] = $ref;
					}
				}
				if ( count( $rows ) < 200 ) {
					break;
				}
			}
		}
		// Different paths may still share an inode after a historical deduplication.
		// On Windows the PHP inode is not reliable, so only report exact paths there.
		$identities = array();
		$pathsByIdentity = array();
		$taskConsumers = array();
		foreach ( $local as $path => $refs ) {
			$stat = '/' === DIRECTORY_SEPARATOR ? @stat( $base . '/' . $path ) : false;
			$identity = false !== $stat && ! empty( $stat['ino'] ) ? $stat['dev'] . ':' . $stat['ino'] : $path;
			$identities[ $path ] = $identity;
			$pathsByIdentity[ $identity ][] = $path;
		}
		foreach ( $local as $path => $refs ) {
			$restricted = array_values( array_filter( $refs, static fn( array $ref ): bool => ! $ref['public_trainer'] ) );
			if ( ! $restricted ) {
				continue;
			}
			$consumers = array();
			foreach ( $restricted as $ref ) {
				$id = $ref['task_id'];
				if ( ! array_key_exists( $id, $taskConsumers ) ) {
					$post = $this->posts->get( $id );
					$kind = $post && PostTypeResolver::isProblemPostType( $post->post_type ) ? 'problem' : 'task';
					$taskConsumers[ $id ] = array();
					foreach ( $this->usage->directMaterialParents( $kind, $id ) as $parent ) {
						$entry = array( 'id' => (int) $parent['id'], 'type' => $parent['type'] );
						if ( PostTypeResolver::isAssessmentPostType( $entry['type'] ) ) {
							$entry['assessment_kind'] = $this->posts->taskMeta( $entry['id'] )['kind'] ?? null;
						}
						$taskConsumers[ $id ][] = $entry;
					}
				}
				$consumers[ $id ] = $taskConsumers[ $id ];
			}
			$publicAliases = array();
			foreach ( $pathsByIdentity[ $identities[ $path ] ] as $otherPath ) {
				if ( $otherPath !== $path && array_filter( $local[ $otherPath ], static fn( array $ref ): bool => $ref['public_trainer'] ) ) {
					$publicAliases[] = $otherPath;
				}
			}
			$result['restricted_files'][] = array(
				'path' => $path,
				'inside_task_directory' => str_starts_with( $path, 'fs-lms/task-files/' ),
				'shared_with_public_trainer' => count( $restricted ) !== count( $refs ),
				'public_inode_aliases' => $publicAliases,
				'references' => $refs,
				'direct_consumers_by_task' => $consumers,
			);
		}
		return $result;
	}
}
