<?php

declare( strict_types=1 );

namespace Inc\DTO\Exam;

/** Метаданные скана без содержимого PDF. Идентификатор меняется при замене файла. */
readonly class ExamScanDTO {
	public function __construct(
		public int $attemptId,
		public string $id,
		public string $name,
		public int $size,
	) {}

	public static function fromArray( array $row ): self {
		return new self( (int) $row['attempt_id'], (string) $row['file_id'], (string) $row['filename'], (int) $row['size_bytes'] );
	}

	public function view(): array {
		return array( 'id' => $this->id, 'name' => $this->name, 'size' => $this->size );
	}
}
