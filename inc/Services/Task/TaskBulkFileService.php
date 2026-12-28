<?php

declare( strict_types=1 );

namespace Inc\Services\Task;

/**
 * Class TaskBulkFileService
 *
 * Переименование файлов заданий под новый номер при массовой правке: `24-123123.txt` → `24003.txt`.
 *
 * Файлы лежат в каталоге загрузок, а задание хранит на них ссылки в полях `file`,
 * `file_primary`, `file_secondary` меты {@see \Inc\Enums\Wp\PostMetaName::Meta}. Имя файла —
 * номер задания; следующие файлы получают суффиксы `-2`, `-3` и т. д. Расширение сохраняется.
 *
 * Правила безопасности:
 * - трогаются только файлы из каталога загрузок этого сайта; чужие ссылки остаются как есть;
 * - файл, на который ссылается ещё какое-то задание, копируется, а не переносится;
 * - вложение медиатеки с миниатюрами не переименовывается (миниатюры осиротели бы);
 * - перенос двухфазный (через временное имя), поэтому обмен именами между двумя заданиями работает.
 *
 * @package Inc\Services\Task
 */
class TaskBulkFileService {

	/** Подключает индекс публичных копий через контейнер. */
	public function __construct( private readonly ?TaskFileDeduplicationService $deduplication = null ) {}

	/** Поля файлов в порядке назначения имён. */
	public const array KEYS = array(
		'file',
		'file_primary',
		'file_secondary',
	);

	public const string MODE_MOVE = 'move';
	public const string MODE_COPY = 'copy';

	/**
	 * Операции с файлами задания под новый номер.
	 *
	 * @param array<string, mixed> $meta    Мета задания (fs_lms_meta)
	 * @param string               $newSlug Новый номер
	 * @param int                  $postId  ID задания (его собственные ссылки на файл не считаются «чужими»)
	 *
	 * @return array{ops: array<int, array<string, mixed>>, warnings: string[]}
	 */
	public function plan( array $meta, string $newSlug, int $postId, bool $preserveOriginal = false, string $subjectKey = '', array $keys = self::KEYS ): array {
		if ( ! ( $meta['rename_files'] ?? true ) ) {
			return array( 'ops' => array(), 'warnings' => array() );
		}
		$ops      = array();
		$warnings = array();
		$fileIndex = 0;
		$reserved = array();
		$seen = array();
		if ( $preserveOriginal ) {
			foreach ( $keys as $key ) {
				$path = is_string( $meta[ $key ] ?? null ) ? $this->inspectLocalUrl( $meta[ $key ] ) : null;
				if ( null !== $path && preg_match( '/^' . preg_quote( $newSlug, '/' ) . '(?:-([2-9]|[1-9][0-9]+))?\.[^.]+$/D', basename( $path ), $match ) ) {
					$reserved[ isset( $match[1] ) ? (int) $match[1] : 1 ] = true;
				}
			}
		}

		foreach ( $keys as $key ) {
			$url = $meta[ $key ] ?? '';
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}

			$from = $this->urlToPath( $url );
			if ( null !== $from && $preserveOriginal && ! $this->isSafeLocalPath( $from ) ) {
				$from = null;
			}
			if ( null === $from ) {
				if ( $preserveOriginal ) {
					$warnings[] = "файл {$key} не относится к поддерживаемому локальному хранилищу ({$url}) — пропущен";
				}
				continue; // Внешняя ссылка — не наш файл.
			}

			$ext = pathinfo( $from, PATHINFO_EXTENSION );
			if ( ! is_file( $from ) ) {
				$warnings[] = "файл {$key} не найден на диске ({$url}) — не переименован";
				continue;
			}
			if ( $preserveOriginal && ( '' === $ext || ! is_readable( $from ) ) ) {
				$warnings[] = "файл {$key} недоступен для чтения или не имеет расширения — пропущен";
				continue;
			}
			$attachmentId = (int) attachment_url_to_postid( $url );
			if ( $attachmentId > 0 && $this->hasThumbnails( $attachmentId ) ) {
				$warnings[] = 'файл ' . basename( $from ) . ' — изображение медиатеки с миниатюрами, не переименован';
				continue;
			}
			$stat = $preserveOriginal ? @stat( $from ) : false;
			$sourceKey = false !== $stat && ! empty( $stat['ino'] ) ? $stat['dev'] . ':' . $stat['ino'] : ( realpath( $from ) ?: $from );
			if ( $preserveOriginal && isset( $seen[ $sourceKey ] ) ) {
				$ops[ $seen[ $sourceKey ] ]['keys'][] = $key;
				continue;
			}
			$numbered = $preserveOriginal && preg_match( '/^' . preg_quote( $newSlug, '/' ) . '(?:-([2-9]|[1-9][0-9]+))?\.[^.]+$/D', basename( $from ) );
			if ( $numbered ) {
				$name = basename( $from );
			} else {
				++$fileIndex;
				while ( isset( $reserved[ $fileIndex ] ) ) {
					++$fileIndex;
				}
				$suffix = 1 === $fileIndex ? '' : '-' . $fileIndex;
				$name = $newSlug . $suffix . ( '' !== $ext ? '.' . $ext : '' );
			}
			$to = $preserveOriginal ? $this->collisionTarget( $subjectKey, $postId, $name ) : dirname( $from ) . '/' . $name;
			if ( $preserveOriginal ) {
				$ownedDir = null === $to ? '' : dirname( $to );
				$sourceDir = dirname( $from );
				$owned = $sourceDir === $ownedDir || ( dirname( $sourceDir ) === $ownedDir && preg_match( '/^v(?:[2-9]|[1-9][0-9]+)$/D', basename( $sourceDir ) ) );
				if ( $numbered && $owned ) {
					continue;
				}
				for ( $version = 2; null !== $to && ( file_exists( $to ) || is_link( $to ) ) && $version <= 1000; ++$version ) {
					$to = $this->collisionTarget( $subjectKey, $postId, $name, $version );
				}
				if ( null === $to || file_exists( $to ) || is_link( $to ) ) {
					$warnings[] = 'файл ' . $name . ' уже существует — переименование пропущено';
					continue;
				}
			} elseif ( basename( $from ) === $name ) {
				continue;
			}

			$ops[] = array(
				'key'           => $key,
				'from'          => $from,
				'to'            => $to,
				'old_url'       => $url,
				'new_url'       => $this->pathToUrl( $to ),
				'mode'          => $preserveOriginal || $this->isShared( $from, $postId ) ? self::MODE_COPY : self::MODE_MOVE,
				'attachment_id' => $attachmentId,
			);
			if ( $preserveOriginal ) {
				$index = array_key_last( $ops );
				$ops[ $index ]['keys'] = array( $key );
				$ops[ $index ]['safe_local'] = true;
				$seen[ $sourceKey ] = $index;
			}
		}

		return array( 'ops' => $ops, 'warnings' => $warnings );
	}

	/** Copy a local file into a task-owned directory, preserving its filename. External links stay links. */
	public function copyForTask( string $url, string $subject, int $taskId ): ?array {
		if ( null === $this->urlToPath( $url ) ) {
			return null;
		}
		$source = $this->inspectLocalUrl( $url );
		if ( null === $source ) {
			throw new \RuntimeException( 'Файл задания недоступен для копирования.' );
		}
		$name = basename( $source );
		$target = $this->collisionTarget( $subject, $taskId, $name );
		for ( $version = 2; null !== $target && ( file_exists( $target ) || is_link( $target ) ) && $version <= 1000; ++$version ) {
			$target = $this->collisionTarget( $subject, $taskId, $name, $version );
		}
		if ( null === $target || file_exists( $target ) || is_link( $target ) ) {
			throw new \RuntimeException( 'Не удалось подобрать имя файла копии.' );
		}
		$op = array(
			'from' => $source,
			'to' => $target,
			'new_url' => $this->pathToUrl( $target ),
			'mode' => self::MODE_COPY,
			'attachment_id' => 0,
			'safe_local' => true,
			'independent' => true,
		);
		$this->execute( array( $op ) );
		return $op;
	}

	/** Строит резервный путь без создания каталогов и без перехода по симлинкам. */
	private function collisionTarget( string $subjectKey, int $postId, string $name, int $version = 1 ): ?string {
		if ( $postId < 1 || ! preg_match( '/^[a-z0-9_-]+$/D', $subjectKey ) ) {
			return null;
		}
		$uploads = wp_get_upload_dir();
		$dir = rtrim( $uploads['basedir'], '/' );
		if ( false === realpath( $dir ) ) {
			return null;
		}
		$parts = array( 'fs-lms', 'task-files', $subjectKey, (string) $postId );
		if ( $version > 1 ) {
			$parts[] = 'v' . $version;
		}
		foreach ( $parts as $part ) {
			$dir .= '/' . $part;
			if ( is_link( $dir ) || ( file_exists( $dir ) && ! is_dir( $dir ) ) ) {
				return null;
			}
		}
		return $dir . '/' . $name;
	}

	/**
	 * Выполняет операции всех заданий партии разом.
	 *
	 * @param array<int, array<string, mixed>> $ops Операции из {@see plan()}
	 *
	 * @throws \RuntimeException Если файл не удалось переместить (уже сделанное откатывается).
	 */
	public function execute( array $ops ): void {
		$paths = array();
		foreach ( $ops as $op ) {
			if ( self::MODE_MOVE === $op['mode'] ) {
				$paths[] = $op['from'];
				$paths[] = $op['to'];
			}
		}
		if ( null !== $this->deduplication && $paths ) {
			$this->deduplication->withPathLocks( $paths, fn() => $this->executeUnlocked( $ops ) );
			return;
		}
		$this->executeUnlocked( $ops );
	}

	/** Выполняет партию под блокировками управляемых путей. */
	private function executeUnlocked( array $ops ): void {
		$done = array();

		try {
			// Копии — первыми: источник ещё на месте.
			foreach ( $ops as $op ) {
				if ( self::MODE_COPY === $op['mode'] ) {
					if ( ! $this->copyExclusive( $op['from'], $op['to'], ! empty( $op['safe_local'] ), ! empty( $op['independent'] ) ) ) {
						throw new \RuntimeException( 'Не удалось скопировать файл ' . basename( $op['from'] ) );
					}
					$done[] = array( 'copied', $op );
				}
			}

			$temps = array();
			foreach ( $ops as $i => $op ) {
				if ( self::MODE_MOVE === $op['mode'] ) {
					$temp = dirname( $op['from'] ) . '/.fsbulk-' . wp_generate_password( 8, false ) . '-' . basename( $op['from'] );
					if ( ! rename( $op['from'], $temp ) ) {
						throw new \RuntimeException( 'Не удалось переместить файл ' . basename( $op['from'] ) );
					}
					$temps[ $i ] = $temp;
					$done[]      = array( 'tempped', $op, $temp );
				}
			}

			foreach ( $temps as $i => $temp ) {
				if ( ! @link( $temp, $ops[ $i ]['to'] ) ) {
					throw new \RuntimeException( 'Не удалось записать файл ' . basename( $ops[ $i ]['to'] ) );
				}
				if ( ! unlink( $temp ) ) {
					unlink( $ops[ $i ]['to'] );
					throw new \RuntimeException( 'Не удалось завершить перенос файла ' . basename( $ops[ $i ]['to'] ) );
				}
				$done[] = array( 'moved', $ops[ $i ], $temp );
			}
		} catch ( \Throwable $e ) {
			$this->undoPartial( $done );
			throw new \RuntimeException( $e->getMessage(), 0, $e );
		}

		foreach ( $ops as $op ) {
			if ( self::MODE_MOVE === $op['mode'] ) {
				$this->deduplication?->forget( $op['from'] );
				$this->deduplication?->remember( $op['to'] );
			}
			if ( self::MODE_MOVE === $op['mode'] && (int) $op['attachment_id'] > 0 ) {
				update_attached_file( (int) $op['attachment_id'], $op['to'] );
			}
		}
	}

	/** Создаёт копию только на свободном пути, не затирая чужой файл при гонке. */
	private function copyExclusive( string $from, string $to, bool $safeLocal = false, bool $independent = false ): bool {
		if ( ! is_dir( dirname( $to ) ) && ! $this->createTaskDirectory( dirname( $to ) ) ) {
			return false;
		}
		if ( $safeLocal && ( ! $this->isSafeLocalPath( $from ) || ! $this->isSafeLocalPath( $to ) ) ) {
			return false;
		}
		if ( $safeLocal && ! $independent && null !== $this->deduplication ) {
			$result = $this->deduplication->tryCopy( $from, $to );
			if ( null !== $result ) {
				return $result;
			}
		}
		$source = @fopen( $from, 'rb' );
		if ( false === $source ) {
			return false;
		}
		$target = @fopen( $to, 'xb' );
		if ( false === $target ) {
			fclose( $source );
			return false;
		}
		$sourceStat = fstat( $source );
		$copied = stream_copy_to_stream( $source, $target );
		$closed = fclose( $target );
		fclose( $source );
		if ( false === $sourceStat || $copied !== $sourceStat['size'] || ! $closed ) {
			unlink( $to );
			return false;
		}
		if ( $safeLocal && ! $independent ) {
			$this->deduplication?->remember( $to );
		}
		return true;
	}

	/** Создаёт только каталог конкретного задания внутри uploads, без симлинков. */
	private function createTaskDirectory( string $target ): bool {
		$uploads = wp_get_upload_dir();
		$base = realpath( $uploads['basedir'] );
		$prefix = rtrim( (string) $uploads['basedir'], '/' ) . '/';
		if ( false === $base || ! str_starts_with( $target, $prefix ) ) {
			return false;
		}
		$relative = substr( $target, strlen( $prefix ) );
		if ( ! preg_match( '#^fs-lms/task-files/[a-z0-9_-]+/[1-9][0-9]*(?:/v(?:[2-9]|[1-9][0-9]+))?$#D', $relative ) ) {
			return false;
		}
		$dir = $base;
		foreach ( explode( '/', $relative ) as $part ) {
			$dir .= '/' . $part;
			if ( is_link( $dir ) || ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755 ) && ! is_dir( $dir ) ) || is_link( $dir ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Возвращает файлы на прежние места (откат партии): перенесённые — обратно, копии — удаляются.
	 *
	 * @param array<int, array<string, mixed>> $ops Операции, ранее переданные в {@see execute()}
	 */
	public function revert( array $ops ): void {
		$paths = array();
		foreach ( $ops as $op ) {
			$paths[] = $op['to'];
			if ( self::MODE_MOVE === $op['mode'] ) {
				$paths[] = $op['from'];
			}
		}
		if ( null !== $this->deduplication && $paths ) {
			$this->deduplication->withPathLocks( $paths, fn() => $this->revertUnlocked( $ops ) );
			return;
		}
		$this->revertUnlocked( $ops );
	}

	/** Откатывает партию под блокировками управляемых путей. */
	private function revertUnlocked( array $ops ): void {
		foreach ( $ops as $op ) {
			if ( self::MODE_COPY === $op['mode'] && is_file( $op['to'] ) ) {
				wp_delete_file( $op['to'] );
				$this->deduplication?->forget( $op['to'] );
			}
		}

		$temps = array();
		foreach ( $ops as $i => $op ) {
			if ( self::MODE_MOVE === $op['mode'] && is_file( $op['to'] ) ) {
				$temp = dirname( $op['to'] ) . '/.fsbulk-' . wp_generate_password( 8, false ) . '-' . basename( $op['to'] );
				if ( rename( $op['to'], $temp ) ) {
					$temps[ $i ] = $temp;
				}
			}
		}

		foreach ( $temps as $i => $temp ) {
			if ( rename( $temp, $ops[ $i ]['from'] ) ) {
				$this->deduplication?->forget( $ops[ $i ]['to'] );
				$this->deduplication?->remember( $ops[ $i ]['from'] );
			}
			if ( (int) $ops[ $i ]['attachment_id'] > 0 ) {
				update_attached_file( (int) $ops[ $i ]['attachment_id'], $ops[ $i ]['from'] );
			}
		}
	}

	/** Путь файла по ссылке, только внутри каталога загрузок; иначе null. */
	public function urlToPath( string $url ): ?string {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}

		$base = (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] );
		$rel  = (string) preg_replace( '#^https?:#i', '', $url );
		if ( ! str_starts_with( $rel, $base . '/' ) || str_contains( $rel, '..' ) ) {
			return null;
		}

		$path = rtrim( $uploads['basedir'], '/' ) . '/' . rawurldecode( ltrim( substr( $rel, strlen( $base ) ), '/' ) );

		return false === strpos( $path, "\0" ) ? $path : null;
	}

	/** Возвращает только существующий читаемый локальный файл с расширением. */
	public function inspectLocalUrl( string $url ): ?string {
		$path = $this->urlToPath( $url );
		if ( null === $path || ! $this->isSafeLocalPath( $path ) || ! is_file( $path ) || ! is_readable( $path ) || '' === pathinfo( $path, PATHINFO_EXTENSION ) ) {
			return null;
		}
		return $path;
	}

	/** Проверяет декодированный путь и реальные границы каталога загрузок. */
	private function isSafeLocalPath( string $path ): bool {
		$uploads = wp_get_upload_dir();
		$base    = realpath( $uploads['basedir'] );
		if ( false === $base || in_array( '..', explode( '/', $path ), true ) ) {
			return false;
		}
		$parent = realpath( dirname( $path ) );
		$file   = realpath( $path );
		$prefix = rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		return false !== $parent && ( $parent === $base || str_starts_with( $parent, $prefix ) )
			&& ( false === $file || str_starts_with( $file, $prefix ) );
	}

	/** Ссылка по пути в каталоге загрузок (схема сайта). */
	private function pathToUrl( string $path ): string {
		$uploads = wp_get_upload_dir();
		$rel     = ltrim( substr( $path, strlen( rtrim( $uploads['basedir'], '/' ) ) ), '/' );

		return rtrim( set_url_scheme( $uploads['baseurl'] ), '/' ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	}

	/** Ссылается ли на файл ещё какое-то задание (кроме этого). */
	private function isShared( string $path, int $postId ): bool {
		global $wpdb;

		$uploads = wp_get_upload_dir();
		$rel     = ltrim( substr( $path, strlen( rtrim( $uploads['basedir'], '/' ) ) ), '/' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id <> %d AND meta_value LIKE %s",
				\Inc\Enums\Wp\PostMetaName::Meta->value,
				$postId,
				'%' . $wpdb->esc_like( $rel ) . '%'
			)
		);

		return $count > 0;
	}

	private function hasThumbnails( int $attachmentId ): bool {
		$meta = wp_get_attachment_metadata( $attachmentId );

		return is_array( $meta ) && ! empty( $meta['sizes'] );
	}

	/** @param array<int, array<int, mixed>> $done */
	private function undoPartial( array $done ): void {
		foreach ( array_reverse( $done ) as $step ) {
			[ $kind, $op ] = $step;
			if ( 'copied' === $kind && is_file( $op['to'] ) ) {
				wp_delete_file( $op['to'] );
				$this->deduplication?->forget( $op['to'] );
			} elseif ( 'moved' === $kind && is_file( $op['to'] ) ) {
				rename( $op['to'], $step[2] );
			}
		}
		foreach ( array_reverse( $done ) as $step ) {
			if ( 'tempped' === $step[0] && isset( $step[2] ) && is_file( $step[2] ) ) {
				rename( $step[2], $step[1]['from'] );
			}
		}
	}
}
