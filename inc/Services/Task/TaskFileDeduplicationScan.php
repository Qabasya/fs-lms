<?php
/**
 * CLI scan and deduplication of public task archives.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Task;

/** Read-only inventory or explicit maintenance pass over public ZIP task copies. */
class TaskFileDeduplicationScan {
	/** Inject the common file operation service. */
	public function __construct( private readonly TaskFileDeduplicationService $files ) {}

	/** Scan eligible archives and optionally link duplicates.
	 *
	 * @param callable(string):void $report Progress reporter.
	 * @throws \RuntimeException On an unsafe root directory.
	 */
	public function run( bool $apply, ?string $subject, callable $report, int $batchSize = 0 ): array {
		$root  = rtrim( (string) wp_get_upload_dir()['basedir'], '/' ) . '/fs-lms/task-files';
		$stats = array_fill_keys( array( 'checked', 'unique', 'duplicates', 'inodes', 'already_linked', 'merged', 'potential_bytes', 'released_bytes', 'logical_bytes', 'duplicate_bytes', 'remaining', 'cleaned_temporary', 'skipped', 'errors' ), 0 );
		if ( ! is_dir( $root ) ) {
			return $stats;
		}
		if ( is_link( $root ) || is_link( dirname( $root ) ) ) {
			throw new \RuntimeException( 'Каталог файлов заданий является символической ссылкой.' );
		}
		if ( $batchSize < 0 || ( null !== $subject && ! preg_match( '/^[a-z0-9_-]+$/D', $subject ) ) ) {
			throw new \RuntimeException( 'Некорректные параметры сканирования.' );
		}
		$groups = array();
		$inodes = array();
		$start  = null === $subject ? $root : $root . '/' . $subject;
		if ( is_link( $start ) ) {
			throw new \RuntimeException( 'Каталог предмета является символической ссылкой.' );
		}
		if ( ! is_dir( $start ) ) {
			return $stats;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $start, \FilesystemIterator::SKIP_DOTS ) );
		if ( $apply ) {
			foreach ( $iterator as $entry ) {
				if ( str_starts_with( $entry->getFilename(), '.fsdedup-' ) && $this->files->cleanupTemporary( $entry->getPathname() ) ) {
					++$stats['cleaned_temporary'];
					$report( 'Удалён прерванный временный файл: ' . $entry->getPathname() );
				}
			}
			$iterator->rewind();
		}
		foreach ( $iterator as $entry ) {
			$path = $entry->getPathname();
			++$stats['checked'];
			try {
				if ( $entry->isLink() || ! $entry->isFile() || null === $this->files->relativePath( $path ) ) {
					++$stats['skipped'];
					$report( 'Пропущен (неподдерживаемый путь): ' . $path );
					continue;
				}
				$stat   = $this->files->fileStat( $path );
				$inode  = null === $stat ? '' : $stat['dev'] . ':' . $stat['ino'];
				$cached = $inodes[ $inode ]['snapshot'] ?? null;
				$info   = null !== $cached && $stat === $cached['stat'] ? $cached : $this->files->fingerprint( $path );
				if ( null === $info ) {
					throw new \RuntimeException( 'Не удалось прочитать неизменный файл.' );
				}
				$stat                        = $info['stat'];
				$inode                       = $stat['dev'] . ':' . $stat['ino'];
				$content                     = $info['hash'] . ':' . $stat['size'];
				$group                       = $content . ':' . $stat['dev'] . ':' . $stat['mode'] . ':' . $stat['uid'] . ':' . $stat['gid'];
				$groups[ $content ]['paths'] = ( $groups[ $content ]['paths'] ?? 0 ) + 1;
				if ( ! isset( $inodes[ $inode ] ) ) {
					$inodes[ $inode ] = array(
						'links'    => $stat['nlink'],
						'paths'    => 0,
						'blocks'   => max( 0, $stat['blocks'] ),
						'group'    => $group,
						'snapshot' => $info,
					);
				}
				++$inodes[ $inode ]['paths'];
				$stats['logical_bytes']    += $stat['size'];
				$groups[ $content ]['size'] = $stat['size'];
				$existing                   = $groups[ $content ]['compatible'][ $group ][ $inode ] ?? null;
				if ( null === $existing || strcmp( $path, $existing ) < 0 ) {
					$groups[ $content ]['compatible'][ $group ][ $inode ] = $path;
				}
				if ( $apply ) {
					$this->files->rememberSnapshot( $path, $info );
				}
			} catch ( \Throwable $error ) {
				++$stats['errors'];
				$report( 'Ошибка: ' . $path . ': ' . $error->getMessage() );
			}
		}
		$stats['unique'] = count( $groups );
		$stats['inodes'] = count( $inodes );
		foreach ( $inodes as $info ) {
			$stats['already_linked'] += $info['paths'] - 1;
		}
		foreach ( $groups as $content => $data ) {
			$stats['duplicates']      += $data['paths'] - 1;
			$stats['duplicate_bytes'] += ( $data['paths'] - 1 ) * $data['size'];
			foreach ( $data['compatible'] as $group => $representatives ) {
				foreach ( $representatives as $inode => $path ) {
					if ( $inodes[ $inode ]['links'] !== $inodes[ $inode ]['paths'] ) {
						unset( $representatives[ $inode ] );
						++$stats['skipped'];
						$report( 'Пропущен inode с неизвестными ссылками: ' . $path );
					}
				}
				asort( $representatives, SORT_STRING );
				$groups[ $content ]['compatible'][ $group ] = $representatives;
				$canonicalInode                             = array_key_first( $representatives );
				foreach ( $representatives as $inode => $path ) {
					if ( $inode !== $canonicalInode ) {
						$stats['potential_bytes'] += $inodes[ $inode ]['blocks'] * 512;
						$stats['remaining']       += $inodes[ $inode ]['paths'];
					}
				}
			}
		}
		if ( ! $apply || $stats['errors'] > 0 ) {
			return $stats;
		}
		// Second traversal keeps only one representative per inode in memory.
		// Every replacement revalidates content; interrupted passes are repeatable.
		$iterator->rewind();
		foreach ( $iterator as $entry ) {
			$path = $entry->getPathname();
			if ( $entry->isLink() || ! $entry->isFile() || null === $this->files->relativePath( $path ) ) {
				continue;
			}
			try {
				$stat = $this->files->fileStat( $path );
				if ( null === $stat ) {
					throw new \RuntimeException( 'Файл изменился при обработке.' );
				}
				$inode    = $stat['dev'] . ':' . $stat['ino'];
				$snapshot = $inodes[ $inode ]['snapshot'] ?? null;
				if ( null === $snapshot ) {
					continue; // New file outside the initial snapshot; a later run will process it.
				}
				$content         = $snapshot['hash'] . ':' . $stat['size'];
				$group           = $inodes[ $inode ]['group'];
				$representatives = $groups[ $content ]['compatible'][ $group ] ?? array();
				if ( count( $representatives ) < 2 || ! isset( $representatives[ $inode ] ) || array_key_first( $representatives ) === $inode ) {
					continue;
				}
				if ( 0 < $batchSize && $stats['merged'] >= $batchSize ) {
					break;
				}
				$canonical = reset( $representatives );
				$released  = $this->files->mergeExisting( $canonical, $path, $snapshot['hash'] );
				if ( null === $released ) {
					++$stats['skipped'];
					$report( 'Не объединён: ' . $path );
					continue;
				}
				++$stats['merged'];
				--$stats['remaining'];
				$stats['released_bytes'] += $released;
				$report( 'Объединён: ' . $path );
			} catch ( \Throwable $error ) {
				++$stats['errors'];
				$report( 'Ошибка: ' . $path . ': ' . $error->getMessage() );
			}
		}
		return $stats;
	}
}
