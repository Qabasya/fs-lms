<?php

declare( strict_types=1 );

namespace Inc\Services\Print;

use Inc\Enums\Access\Capability;
use Inc\Enums\Print\PrintDocument;
use Inc\Enums\Print\PrintField;

final class PrintCenterView {
	public function __construct( private readonly PrintCenterService $printCenter ) {}

	public function data(): array {
		$documents = array_map(
			fn( PrintDocument $d ): array => array(
				'value'        => $d->value,
				'label'        => $d->label(),
				'button_label' => $d->buttonLabel(),
				'has_template' => $this->printCenter->hasTemplate( $d ),
				'needs_input'  => $d->needsInput(),
			),
			PrintDocument::cases()
		);

		return array(
			'documents'    => $documents,
			'field_groups' => PrintField::grouped(),
			'programs'     => $this->printCenter->programs(),
			'can_export'   => current_user_can( Capability::ExportPII->value ),
		);
	}

}
