<?php

declare( strict_types=1 );

namespace Inc\Services\Task;

use Inc\Managers\Wp\MediaManager;

/** Independent file references for a newly copied task. */
class TaskFileCopyService {
	public function __construct(
		private readonly TaskBulkFileService $files,
		private readonly MediaManager $media,
	) {}

	/** The caller owns rollback of the new posts and completed filesystem operations. */
	public function copyMeta( array $meta, string $subject, int $taskId, array &$createdIds, array &$fileOps ): array {
		foreach ( TaskBulkFileService::KEYS as $field ) {
			$url = $meta[ $field ] ?? '';
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$op = $this->files->copyForTask( $url, $subject, $taskId );
			if ( null !== $op ) {
				$fileOps[] = $op;
				$meta[ $field ] = $op['new_url'];
			}
		}
		$attachments = array();
		foreach ( (array) ( $meta['task_materials']['attachment_ids'] ?? array() ) as $index => $rawId ) {
			$id = (int) $rawId;
			if ( ! isset( $attachments[ $id ] ) ) {
				$source = $this->media->describe( $id );
				$op = null === $source ? null : $this->files->copyForTask( $source['url'], $subject, $taskId );
				if ( null === $op ) {
					throw new \RuntimeException( 'Вложение #' . $id . ' недоступно для копирования.' );
				}
				$fileOps[] = $op;
				$copy = $this->media->createAttachmentForFile( $op['to'], $taskId );
				$createdIds[] = $copy;
				$attachments[ $id ] = $copy;
			}
			$meta['task_materials']['attachment_ids'][ $index ] = $attachments[ $id ];
		}
		return $meta;
	}

	public function rollbackFiles( array $ops ): void {
		$this->files->revert( $ops );
	}

	public function deleteAttachments( array $ids ): void {
		foreach ( $ids as $id ) {
			$this->media->delete( (int) $id );
		}
	}
}
