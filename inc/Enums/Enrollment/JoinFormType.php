<?php

declare( strict_types=1 );

namespace Inc\Enums\Enrollment;

enum JoinFormType: string {
	case Contract = 'contract';
	case Offer = 'offer';
}
