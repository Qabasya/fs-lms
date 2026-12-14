<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

/** HTTP-выдача после доменной проверки доступа. Не кешируется и не встраивается в чужую страницу. */
class ExamScanResponder {
	public function send( ?array $file, bool $download ): void {
		if ( null === $file ) {
			nocache_headers();
			wp_die( 'Файл недоступен.', '', array( 'response' => 404 ) );
			return;
		}
		$meta = $file['meta'];
		$content = $file['content'];
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'none'" );
		header( 'X-Frame-Options: DENY' );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="exam-scan.pdf"; filename*=UTF-8\'\'' . rawurlencode( $meta->name ) );
		header( 'Content-Length: ' . strlen( $content ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- бинарный PDF.
		echo $content;
		exit;
	}
}
