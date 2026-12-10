<?php

declare( strict_types=1 );

namespace Inc\Services\Seo;

/**
 * Выбирает сохранённый оригинал вложения только для социальных превью.
 * TheDock записывает имя оригинала в стандартное поле original_image WordPress.
 */
class SocialImageService {

	private const COMPATIBLE_MIMES = array( 'image/jpeg', 'image/png', 'image/gif' );

	/**
	 * Rank Math передаёт ID выбранного вложения вместе с адресом и размерами.
	 * При отсутствии оригинала оставляем исходное превью без изменений.
	 *
	 * @param array<string, mixed> $image Данные изображения Rank Math.
	 * @return array<string, mixed>
	 */
	public function preferOriginal( array $image ): array {
		$url  = (string) ( $image['url'] ?? '' );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'avif', 'webp' ), true ) ) {
			return $image;
		}

		$id = (int) ( $image['id'] ?? 0 );
		if ( $id <= 0 ) {
			$id = attachment_url_to_postid( $url );
		}
		if ( $id <= 0 ) {
			return $image;
		}

		$original     = wp_get_original_image_path( $id );
		$original_url = wp_get_original_image_url( $id );
		if ( ! is_string( $original ) || ! is_string( $original_url ) || '' === $original_url || ! is_file( $original ) || ! is_readable( $original ) ) {
			return $image;
		}

		$info = wp_getimagesize( $original );
		if ( ! is_array( $info ) || ! in_array( $info['mime'] ?? '', self::COMPATIBLE_MIMES, true ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return $image;
		}

		return array_merge(
			$image,
			array(
				'url'    => $original_url,
				'width'  => (int) $info[0],
				'height' => (int) $info[1],
				'type'   => $info['mime'],
			)
		);
	}
}
