<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

use Inc\DTO\Exam\ExamScanDTO;
use Inc\Enums\Settings\TableName;
use Inc\Services\Security\PiiCryptoService;

/** Один PDF на попытку. Обычные запросы читают только метаданные. */
class ExamScanRepository extends AbstractExamRepository {

	private string $table;

	public function __construct( private readonly PiiCryptoService $crypto, ?\wpdb $wpdb = null ) {
		parent::__construct( $wpdb );
		$this->table = TableName::ExamScans->prefixed();
	}

	public function metadata( int $attemptId ): ?ExamScanDTO {
		$row = $this->readRow( $this->wpdb->prepare( 'SELECT attempt_id, file_id, name_enc, size_bytes FROM %i WHERE attempt_id = %d', $this->table, $attemptId ) );
		return null === $row ? null : $this->decodeMeta( $row );
	}

	public function exists( int $attemptId ): bool {
		return 1 === $this->readInt( $this->wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE attempt_id = %d AND size_bytes > 0 AND OCTET_LENGTH(content) = size_bytes + %d',
			$this->table, $attemptId, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES
		) );
	}

	private function decodeMeta( array $row ): ExamScanDTO {
		$row['filename'] = $this->crypto->decrypt( $row['name_enc'] );
		return ExamScanDTO::fromArray( $row );
	}

	/** Содержимое возвращается только для конкретной текущей версии файла. */
	public function read( int $attemptId, string $fileId ): ?array {
		$row = $this->readRow( $this->wpdb->prepare( 'SELECT attempt_id, file_id, name_enc, size_bytes, content FROM %i WHERE attempt_id = %d AND file_id = %s', $this->table, $attemptId, $fileId ) );
		if ( null === $row || ! is_string( $row['content'] ) || strlen( $row['content'] ) !== (int) $row['size_bytes'] + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		return array( 'meta' => $this->decodeMeta( $row ), 'content' => $this->crypto->decrypt( $row['content'] ) );
	}

	public function replace( ExamScanDTO $scan, string $content ): bool {
		// ASCII-передача не зависит от charset соединения. Ошибка не должна писать PDF в журнал SQL.
		$previous = $this->wpdb->suppress_errors( true );
		try {
			$name = base64_encode( $this->crypto->encrypt( $scan->name ) );
			$encrypted = base64_encode( $this->crypto->encrypt( $content ) );
			$sql = null === $this->metadata( $scan->attemptId )
				? $this->wpdb->prepare(
					'INSERT INTO %i (attempt_id, file_id, name_enc, size_bytes, content) VALUES (%d, %s, FROM_BASE64(%s), %d, FROM_BASE64(%s))',
					$this->table, $scan->attemptId, $scan->id, $name, $scan->size, $encrypted
				)
				: $this->wpdb->prepare(
					'UPDATE %i SET file_id = %s, name_enc = FROM_BASE64(%s), size_bytes = %d, content = FROM_BASE64(%s) WHERE attempt_id = %d',
					$this->table, $scan->id, $name, $scan->size, $encrypted, $scan->attemptId
				);
			// Не используем AbstractExamRepository::write(): его сообщение при ошибке может содержать SQL.
			return false !== $this->wpdb->query( $sql );
		} finally {
			$this->wpdb->suppress_errors( $previous );
		}
	}

	public function deleteByAttempt( int $attemptId ): bool {
		return false !== $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE attempt_id = %d', $this->table, $attemptId ) );
	}
}
