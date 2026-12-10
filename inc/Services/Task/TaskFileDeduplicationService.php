<?php
/**
 * Public task archive filesystem operations.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Task;

// Native filesystem operations are required for inode checks, exclusive creation and atomic publication.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions

use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\TaskFileIndexRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Shared\PluginLogger;

/** Deduplicates immutable public task archives, not mutable media originals. */
class TaskFileDeduplicationService {
	/** Inject the advisory index and task ownership guard. */
	public function __construct(
		private readonly TaskFileIndexRepository $index,
		private readonly PostManager $posts,
	) {}

	/** The first supported family is ZIP; other formats keep the old copy path. */
	public function relativePath( string $path, bool $requirePublished = true ): ?string {
		$base = rtrim( (string) wp_get_upload_dir()['basedir'], '/' );
		if ( '' === $base || ! str_starts_with( $path, $base . '/' ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $base ) + 1 );
		if ( ! preg_match( '#^fs-lms/task-files/([a-z0-9_-]+)/([1-9][0-9]*)/(?:v(?:[2-9]|[1-9][0-9]+)/)?[1-9][0-9]*(?:-[2-9]|-[1-9][0-9]+)?\.zip$#iD', $relative, $match ) ) {
			return null;
		}
		$current = $base;
		if ( is_link( $current ) || false === realpath( $current ) ) {
			return null;
		}
		foreach ( explode( '/', $relative ) as $part ) {
			$current .= '/' . $part;
			clearstatcache( true, $current );
			if ( is_link( $current ) ) {
				return null;
			}
		}
		if ( $requirePublished ) {
			$post = $this->posts->get( (int) $match[2] );
			if ( null === $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) || PostTypeResolver::tasks( $match[1] ) !== $post->post_type ) {
				return null;
			}
		}
		return $relative;
	}

	/** Lock managed directory entries in a stable order before any rename or unlink.
	 *
	 * @throws \RuntimeException When a competing mutation owns a path.
	 */
	public function withPathLocks( array $paths, callable $operation ): mixed {
		$keys = array();
		foreach ( $paths as $path ) {
			$relative = $this->relativePath( $path, false );
			if ( null !== $relative ) {
				$keys[] = 'path:' . $relative;
			}
		}
		$keys = array_unique( $keys );
		sort( $keys, SORT_STRING );
		$held = array();
		try {
			foreach ( $keys as $key ) {
				if ( ! $this->index->acquire( $key ) ) {
					throw new \RuntimeException( 'Файл занят другой операцией. Повторите попытку.' );
				}
				$held[] = $key;
			}
			return $operation();
		} finally {
			foreach ( array_reverse( $held ) as $key ) {
				try {
					$this->index->release( $key );
				} catch ( \Throwable $error ) {
					PluginLogger::warning( 'TaskFileDeduplication', 'Не удалось освободить блокировку пути.' );
				}
			}
		}
	}

	/** Null means ordinary exclusive copying must be used by the caller. */
	public function tryCopy( string $source, string $target ): ?bool {
		$relative = $this->relativePath( $target );
		if ( null === $relative ) {
			return null;
		}
		$sourceInfo = $this->fingerprint( $source );
		$parent     = @stat( dirname( $target ) );
		if ( null === $sourceInfo || false === $parent ) {
			return null;
		}
		$hash   = $sourceInfo['hash'];
		$locked = false;
		try {
			$locked = $this->index->acquire( $hash );
			if ( ! $locked ) {
				PluginLogger::warning( 'TaskFileDeduplication', 'Блокировка недоступна, обычное копирование.' );
				return null;
			}
			// The source may have changed while waiting for the content lock.
			if ( $sourceInfo !== $this->fingerprint( $source ) || null === $this->relativePath( $target ) ) {
				return null;
			}
			clearstatcache( true, $target );
			if ( file_exists( $target ) || is_link( $target ) ) {
				return false;
			}
			$base       = rtrim( (string) wp_get_upload_dir()['basedir'], '/' );
			$candidates = $this->index->candidates( $hash, $sourceInfo['stat']['size'], $parent['dev'] );
			foreach ( $candidates as $candidate ) {
				$path = $base . '/' . $candidate;
				$info = $this->relativePath( $path ) === $candidate ? $this->fingerprint( $path ) : null;
				if ( null === $info || $hash !== $info['hash'] || $sourceInfo['stat']['size'] !== $info['stat']['size'] || $parent['dev'] !== $info['stat']['dev'] ) {
					$this->index->forget( $candidate );
					continue;
				}
				if ( ! $this->allLinksManaged( $base, $candidates, $info['stat'] ) ) {
					continue;
				}
				if ( ! function_exists( 'posix_geteuid' ) || ! function_exists( 'posix_getegid' )
					|| posix_geteuid() !== $info['stat']['uid']
					|| ( ( $parent['mode'] & 02000 ) ? $parent['gid'] : posix_getegid() ) !== $info['stat']['gid']
					|| ( $info['stat']['mode'] & 07777 ) !== ( 0666 & ~umask() ) ) {
					continue;
				}
				if ( $sourceInfo !== $this->fingerprint( $source ) ) {
					return null;
				}
				if ( $this->hardLink( $path, $target ) ) {
					$linked = $this->fingerprint( $target );
					if ( null === $linked || $linked['hash'] !== $hash || $linked['stat']['ino'] !== $info['stat']['ino'] || $linked['stat']['dev'] !== $info['stat']['dev'] ) {
						@unlink( $target );
						return null;
					}
					try {
						$this->rememberSnapshot( $target, $linked );
					} catch ( \Throwable $error ) {
						PluginLogger::warning( 'TaskFileDeduplication', 'Не удалось обновить индекс.' );
					}
					return true;
				}
				clearstatcache( true, $target );
				if ( file_exists( $target ) || is_link( $target ) ) {
					return false;
				}
			}
			// Keep the lock through the first physical copy so two simultaneous
			// uploads can immediately find one another.
			$result = $this->publishCopy( $source, $target, $hash );
			if ( $result ) {
				$this->remember( $target );
			}
			return $result;
		} catch ( \Throwable $error ) {
			PluginLogger::warning( 'TaskFileDeduplication', 'Индекс недоступен, обычное копирование.', array( 'error' => $error->getMessage() ) );
			return null;
		} finally {
			if ( $locked ) {
				try {
					$this->index->release( $hash );
				} catch ( \Throwable $error ) {
					PluginLogger::warning( 'TaskFileDeduplication', 'Не удалось освободить блокировку.' );
				}
			}
		}
	}

	/** Reject an inode with links that cannot be accounted for inside the public store. */
	private function allLinksManaged( string $base, array $candidates, array $stat ): bool {
		if ( 1 === $stat['nlink'] ) {
			return true;
		}
		$count = 0;
		foreach ( $candidates as $relative ) {
			$path = $base . '/' . $relative;
			if ( $this->relativePath( $path ) !== $relative ) {
				continue;
			}
			clearstatcache( true, $path );
			$other = @stat( $path );
			if ( false !== $other && $stat['dev'] === $other['dev'] && $stat['ino'] === $other['ino'] ) {
				++$count;
			}
		}
		return $count === $stat['nlink'];
	}

	/**
	 * Existing copies are joined only when their contents and ownership agree.
	 * Returns the actually released allocated bytes (zero for an already linked inode).
	 * null means no replacement was performed.
	 */
	public function mergeExisting( string $canonical, string $target, string $hash ): ?int {
		return $this->withPathLocks( array( $canonical, $target ), fn(): ?int => $this->mergeLocked( $canonical, $target, $hash ) );
	}

	/** Revalidate both paths under their locks and the content lock. */
	private function mergeLocked( string $canonical, string $target, string $hash ): ?int {
		if ( $canonical === $target || null === $this->relativePath( $canonical ) || null === $this->relativePath( $target ) ) {
			return null;
		}
		if ( ! $this->index->acquire( $hash ) ) {
			return null;
		}
		$temp = null;
		try {
			$source = $this->fingerprint( $canonical );
			$old    = $this->fingerprint( $target );
			if ( null === $source || null === $old || $hash !== $source['hash'] || $hash !== $old['hash'] ) {
				return null;
			}
			foreach ( array( 'dev', 'size', 'uid', 'gid', 'mode' ) as $key ) {
				if ( $source['stat'][ $key ] !== $old['stat'][ $key ] ) {
					return null;
				}
			}
			$base       = rtrim( (string) wp_get_upload_dir()['basedir'], '/' );
			$candidates = $this->index->candidates( $hash, $source['stat']['size'], $source['stat']['dev'] );
			if ( ! $this->allLinksManaged( $base, $candidates, $source['stat'] ) || ! $this->allLinksManaged( $base, $candidates, $old['stat'] ) ) {
				return null;
			}
			if ( $source['stat']['ino'] === $old['stat']['ino'] ) {
				$this->remember( $target );
				return 0;
			}
			$pending = dirname( $target ) . '/.fsdedup-' . $hash . '-' . bin2hex( random_bytes( 12 ) );
			if ( ! $this->hardLink( $canonical, $pending ) ) {
				return null;
			}
			$temp   = $pending;
			$linked = $this->fingerprint( $temp );
			if ( null === $linked || $hash !== $linked['hash'] || $linked['stat']['ino'] !== $source['stat']['ino']
				|| $linked['stat']['dev'] !== $source['stat']['dev']
				|| null === $this->relativePath( $target ) || $old !== $this->fingerprint( $target ) ) {
				return null;
			}
			if ( ! @rename( $temp, $target ) ) {
				return null;
			}
			$temp = null;
			$this->remember( $target );
			return 1 === $old['stat']['nlink'] ? max( 0, $old['stat']['blocks'] ) * 512 : 0;
		} finally {
			if ( null !== $temp ) {
				@unlink( $temp );
			}
			$this->index->release( $hash );
		}
	}

	/** Register a completed copy; ordinary web requests tolerate index errors.
	 *
	 * @throws \Throwable In strict CLI mode.
	 */
	public function remember( string $path, bool $strict = false ): void {
		try {
			$relative = $this->relativePath( $path );
			$info     = null === $relative ? null : $this->fingerprint( $path );
			if ( null !== $info ) {
				$this->index->remember( $relative, $info['hash'], $info['stat'] );
			} elseif ( $strict ) {
				throw new \RuntimeException( 'Не удалось индексировать файл.' );
			}
		} catch ( \Throwable $error ) {
			if ( $strict ) {
				throw $error;
			}
			PluginLogger::warning( 'TaskFileDeduplication', 'Не удалось обновить индекс.', array( 'error' => $error->getMessage() ) );
		}
	}

	/** Remove the advisory row, even when its owning task was deleted. */
	public function forget( string $path ): void {
		try {
			$relative = $this->relativePath( $path, false );
			if ( null !== $relative ) {
				$this->index->forget( $relative );
			}
		} catch ( \Throwable $error ) {
			PluginLogger::warning( 'TaskFileDeduplication', 'Не удалось очистить индекс.', array( 'error' => $error->getMessage() ) );
		}
	}

	/** Remove an abandoned private staging entry, never a public archive.
	 *
	 * The content lock is held by every creator of these names. The grace
	 * period makes cleanup conservative after errors or an interrupted upload.
	 */
	public function cleanupTemporary( string $path ): bool {
		if ( ! preg_match( '/^\.fsdedup-([a-f0-9]{64})-[a-f0-9]{24}$/D', basename( $path ), $match )
			|| null === $this->relativePath( dirname( $path ) . '/1.zip' ) ) {
			return false;
		}
		$stat = $this->fileStat( $path );
		if ( null === $stat || $stat['mtime'] > time() - 3600 || ! $this->index->acquire( $match[1] ) ) {
			return false;
		}
		try {
			return $stat === $this->fileStat( $path ) && @unlink( $path );
		} finally {
			$this->index->release( $match[1] );
		}
	}

	/** Read the current identity without opening the file.
	 *
	 * @return array<string,int>|null
	 */
	public function fileStat( string $path ): ?array {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$stat = @stat( $path );
		return false === $stat ? null : array_intersect_key( $stat, array_flip( array( 'dev', 'ino', 'size', 'mtime', 'ctime', 'mode', 'uid', 'gid', 'nlink', 'blocks' ) ) );
	}

	/** Compute a streaming hash and verify that the file remained unchanged.
	 *
	 * @return array{hash:string,stat:array}|null
	 */
	public function fingerprint( string $path ): ?array {
		$before = $this->fileStat( $path );
		if ( null === $before ) {
			return null;
		}
		$hash  = @hash_file( 'sha256', $path );
		$after = $this->fileStat( $path );
		if ( false === $hash || $before !== $after ) {
			return null;
		}
		return array(
			'hash' => $hash,
			'stat' => $after,
		);
	}

	/** Persist a verified scan snapshot without re-reading the archive.
	 *
	 * @throws \RuntimeException When the path has changed since the scan.
	 */
	public function rememberSnapshot( string $path, array $info ): void {
		$relative = $this->relativePath( $path );
		if ( null === $relative || $info['stat'] !== $this->fileStat( $path ) ) {
			throw new \RuntimeException( 'Файл изменился при индексации.' );
		}
		$this->index->remember( $relative, $info['hash'], $info['stat'] );
	}

	/** Stage and verify the first copy before publishing its directory entry. */
	private function publishCopy( string $source, string $target, string $hash ): bool {
		$temp = dirname( $target ) . '/.fsdedup-' . $hash . '-' . bin2hex( random_bytes( 12 ) );
		if ( ! $this->exclusiveCopy( $source, $temp ) ) {
			return false;
		}
		try {
			$info = $this->fingerprint( $temp );
			if ( null === $info || $hash !== $info['hash'] || null === $this->relativePath( $target ) ) {
				return false;
			}
			if ( $this->hardLink( $temp, $target ) ) {
				return true;
			}
			// No hard-link support: use exclusive file creation rather than overwrite.
			return $this->exclusiveCopy( $temp, $target );
		} finally {
			@unlink( $temp );
		}
	}

	/** Native link operation; unsupported filesystems return false. */
	protected function hardLink( string $source, string $target ): bool {
		return function_exists( 'link' ) && @link( $source, $target );
	}

	/** Exclusive regular copy; never writes to an existing inode. */
	private function exclusiveCopy( string $source, string $target ): bool {
		$input = @fopen( $source, 'rb' );
		if ( false === $input ) {
			return false;
		}
		$output = @fopen( $target, 'xb' );
		if ( false === $output ) {
			fclose( $input );
			return false;
		}
		$stat   = fstat( $input );
		$bytes  = stream_copy_to_stream( $input, $output );
		$closed = fclose( $output );
		fclose( $input );
		if ( false === $stat || $bytes !== $stat['size'] || ! $closed ) {
			@unlink( $target );
			return false;
		}
		return true;
	}
}
