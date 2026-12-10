<?php

declare( strict_types=1 );

namespace Inc\Services\Media;

/** Разметка обложек через метаданные WordPress и srcset, без изменения оригиналов. */
class ArticleImageMarkup {

	public const SIDEBAR_SMALL = 'fs-lms-sidebar-small';
	public const SIDEBAR_RETINA = 'fs-lms-sidebar-retina';

	public static function registerSizes(): void {
		// Пропорциональные размеры: CSS и дальше определяет обрезку в карточке.
		add_image_size( self::SIDEBAR_SMALL, 120, 0, false );
		add_image_size( self::SIDEBAR_RETINA, 240, 0, false );
	}

	/**
	 * @param int $post_id ID статьи (обложка берётся из медиа-библиотеки).
	 * @param string $fallback_url Адрес из DTO, в том числе из сохранённого кеша каталога.
	 * @param string $context sidebar|card|carousel|cover.
	 */
	public static function render( int $post_id, string $fallback_url, string $context ): string {
		$size = 'medium';
		$attrs = array(
			'alt'      => '',
			'loading'  => 'lazy',
			'decoding' => 'async',
			'class'    => 'fs-subject-card-thumb',
			'sizes'    => '270px',
		);
		$attachment_id = $post_id > 0 ? (int) get_post_thumbnail_id( $post_id ) : 0;

		if ( 'sidebar' === $context ) {
			$size = $attachment_id > 0 && image_get_intermediate_size( $attachment_id, self::SIDEBAR_SMALL )
				? self::SIDEBAR_SMALL
				: 'medium';
			$attrs['class'] = 'fs-sidebar-article-thumb';
			$attrs['sizes'] = '116px';
		} elseif ( 'carousel' === $context ) {
			$attrs['sizes'] = '(max-width: 600px) 180px, 270px';
		} elseif ( 'cover' === $context ) {
			$size = 'large';
			$attrs['class'] = '';
			$attrs['sizes'] = '(max-width: 800px) calc(100vw - 32px), 760px';
			$attrs['loading'] = 'eager';
		}

		$image = $attachment_id > 0 ? wp_get_attachment_image( $attachment_id, $size, false, $attrs ) : '';
		if ( '' !== $image || '' === $fallback_url ) {
			return $image;
		}

		// Старый кеш или внешняя обложка без ID вложения.
		return sprintf(
			'<img src="%s" class="%s" alt="" loading="%s" decoding="async" />',
			esc_url( $fallback_url ),
			esc_attr( $attrs['class'] ),
			esc_attr( $attrs['loading'] )
		);
	}
}
