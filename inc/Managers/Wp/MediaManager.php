<?php

declare( strict_types=1 );

namespace Inc\Managers\Wp;

use Inc\Shared\Traits\ScopedFilter;

class MediaManager {

	use ScopedFilter;

	private const ALLOWED_MIME_TYPES = array(
		'image/jpeg',
		'image/png',
		'image/gif',
		// T13.2 (Эпик 13): фото с телефонов + материалы ЕГЭ/ОГЭ (презентация, программа).
		'image/webp',
		'image/heic',
		'image/heif',
		'application/pdf',
		'application/msword',
		'application/vnd.ms-powerpoint',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		// Таблицы: .xls принимается медиатекой WP по умолчанию, значит и формы
		// плагина, и пакет переноса предмета обязаны их принимать.
		'application/vnd.ms-excel',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		// OpenDocument (LibreOffice/OpenOffice) — тот же класс материалов, что и
		// .docx/.pptx выше, некоторые ученики/авторы работают только в нём.
		'application/vnd.oasis.opendocument.text',
		'application/vnd.oasis.opendocument.presentation',
		'application/vnd.oasis.opendocument.spreadsheet',
		'text/plain',
		// Файлы данных с дробями через запятую («1,5») libmagic принимает за CSV —
		// это тот же плейнтекст (данные ЕГЭ, задание 27).
		'text/csv',
		'application/csv',
		'text/x-python',
		// Архив с решением (несколько файлов проекта, скрипт + данные и т.п.).
		'application/zip',
		'application/x-zip-compressed',
		// RAR: libmagic в зависимости от версии отдаёт один из этих типов.
		'application/vnd.rar',
		'application/x-rar',
		'application/x-rar-compressed',
		'application/rar',
	);

	private const MAX_SIZE_BYTES = 20 * 1024 * 1024; // 20 MB (T13.2: фото решений с телефона)

	public function hasUpload( string $fileKey ): bool {
		return isset( $_FILES[ $fileKey ]['error'] ) && UPLOAD_ERR_NO_FILE !== $_FILES[ $fileKey ]['error'];
	}

	/**
	 * Загружает файл из формы в Media Library.
	 *
	 * @param string $fileKey     Ключ в $_FILES.
	 * @param int    $postParent  Родительский пост (0 = без привязки).
	 * @return int attachment_id
	 * @throws \RuntimeException При ошибке загрузки или невалидном файле.
	 */
	public function uploadFromRequest( string $fileKey, int $postParent = 0 ): int {
		// Прямой $_FILES легален: MediaManager — слой-обёртка WP upload API,
		// $_FILES — его транспорт (аналогично «add_action внутри Managers» из CLAUDE.md).
		if ( ! isset( $_FILES[ $fileKey ] ) ) {
			throw new \RuntimeException( 'Файл не найден в запросе.' );
		}

		$file = $_FILES[ $fileKey ];
		if ( ! is_int( $file['error'] ) ) {
			throw new \RuntimeException( 'Ожидался один файл.' );
		}
		if ( $file['error'] !== UPLOAD_ERR_OK ) {
			throw new \RuntimeException( 'Ошибка загрузки файла (код ' . $file['error'] . ').' );
		}

		if ( $file['size'] > self::MAX_SIZE_BYTES ) {
			throw new \RuntimeException( 'Файл превышает допустимый размер 20 МБ.' );
		}

		$type = mime_content_type( $file['tmp_name'] );
		if ( ! $this->isAllowedMime( (string) $type ) ) {
			throw new \RuntimeException( 'Недопустимый тип файла.' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// T13.2: точечно расширяем WP-whitelist ТОЛЬКО на время нашей (уже
		// провалидированной finfo-проверкой выше) загрузки: .py/.heic/.rar нет в
		// дефолтном wp_check_filetype, глобально загрузки не ослабляем.
		$attachmentId = $this->withFilter(
			'upload_mimes',
			$this->extendUploadMimes( ... ),
			static fn() => media_handle_upload( $fileKey, $postParent )
		);

		if ( is_wp_error( $attachmentId ) ) {
			throw new \RuntimeException( $attachmentId->get_error_message() );
		}

		return (int) $attachmentId;
	}

	/**
	 * Фильтр 'wp_check_filetype_and_ext': спасает .txt и .kum (КуМир), которые finfo принял за CSV.
	 *
	 * Текстовые файлы, где строки вида «1,5» (дробная часть через запятую — данные
	 * ЕГЭ, задание 27), libmagic определяет как text/csv; ядро видит расхождение
	 * с заявленным для .txt text/plain и запрещает загрузку («вам не разрешено
	 * загрузить этот тип файла»). Послабление ядра одностороннее (реальный
	 * text/plain при заявленном CSV прощается, обратное — нет), поэтому для пары
	 * «.txt + реальный CSV» возвращаем штатный text/plain.
	 *
	 * @param array{ext: string|false, type: string|false, proper_filename: string|false} $check    Результат проверки ядра.
	 * @param string                                                                      $file     Путь к временному файлу.
	 * @param string                                                                      $filename Исходное имя файла.
	 * @param string[]|null                                                               $mimes    Разрешённые MIME-типы.
	 * @param string|false                                                                $realMime Реальный MIME по finfo.
	 * @return array{ext: string|false, type: string|false, proper_filename: string|false}
	 */
	public function allowTxtDetectedAsCsv( array $check, string $file, string $filename, $mimes, $realMime ): array {
		if ( false !== $check['type'] ) {
			return $check;
		}

		$ext = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'txt', 'kum' ), true ) || ! in_array( $realMime, array( 'text/csv', 'application/csv' ), true ) ) {
			return $check;
		}

		$check['ext']  = $ext;
		$check['type'] = 'text/plain';

		return $check;
	}

	/**
	 * Допустим ли реальный (finfo) тип содержимого. Единый белый список: им же
	 * пользуется пакет переноса предмета ({@see \Inc\Services\Subject\Bundle\MediaSideloader}).
	 */
	public function isAllowedMime( string $type ): bool {
		return in_array( $type, self::ALLOWED_MIME_TYPES, true );
	}

	/**
	 * Фильтр 'upload_mimes': расширения плагина, которых нет в дефолте WP. Вешать только
	 * на время загрузки (см. {@see ScopedFilter::withFilter()}) — глобально загрузки не ослабляем.
	 *
	 * @param array<string,string> $mimes Расширение => MIME
	 * @return array<string,string>
	 */
	public function extendUploadMimes( array $mimes ): array {
		$mimes['ods']  = 'application/vnd.oasis.opendocument.spreadsheet';
		$mimes['odt']  = 'application/vnd.oasis.opendocument.text';
		$mimes['odp']  = 'application/vnd.oasis.opendocument.presentation';
		$mimes['xls']  = 'application/vnd.ms-excel';
		$mimes['xlsx'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
		$mimes['doc']  = 'application/msword';
		$mimes['docx'] = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
		$mimes['pptx'] = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
		$mimes['txt']  = 'text/plain';
		$mimes['py']   = 'text/x-python';
		$mimes['heic'] = 'image/heic';
		$mimes['heif'] = 'image/heif';
		$mimes['rar']  = 'application/vnd.rar';
		$mimes['kum']  = 'text/plain'; // программы КуМир (станция КЕГЭ): обычный текст
		return $mimes;
	}

	public function delete( int $attachmentId ): bool {
		return (bool) wp_delete_attachment( $attachmentId, true );
	}

	/** Регистрирует уже созданную копию, не меняя исходное вложение. */
	public function createAttachmentForFile( string $path, int $postId ): int {
		$type = wp_check_filetype( basename( $path ), $this->extendUploadMimes( get_allowed_mime_types() ) );
		$id = wp_insert_attachment( array(
			'post_mime_type' => $type['type'] ?: 'application/octet-stream',
			'post_title' => pathinfo( $path, PATHINFO_FILENAME ),
			'post_status' => 'inherit',
		), $path, $postId, true );
		if ( is_wp_error( $id ) || ! $id ) {
			throw new \RuntimeException( 'Не удалось зарегистрировать копию вложения.' );
		}
		return (int) $id;
	}

	/**
	 * Описание вложения для интерфейса: ссылка, имя, MIME. null — вложения нет.
	 *
	 * @return array{url: string, name: string, mime: string}|null
	 */
	public function describe( int $attachmentId ): ?array {
		$url = $attachmentId ? $this->url( $attachmentId ) : '';
		if ( '' === $url ) {
			return null;
		}

		return array(
			'url'  => $url,
			'name' => get_the_title( $attachmentId ) ?: "Файл #{$attachmentId}",
			'mime' => get_post_mime_type( $attachmentId ) ?: '',
		);
	}

	public function url( int $attachmentId ): string {
		return (string) wp_get_attachment_url( $attachmentId );
	}
}
