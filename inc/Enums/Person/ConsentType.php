<?php

declare( strict_types=1 );

namespace Inc\Enums\Person;

enum ConsentType: string {
	/** Согласие на обработку персональных данных */
	case PdProcessing = 'pd_processing';

	case PublicOffer = 'public_offer';

	case OfferRead = 'offer_read';

	/** Согласие на обработку персональных данных ребёнка */
	case PdChildProcessing = 'pd_child_processing';

	/** Согласие на передачу персональных данных */
	case PdTransfer = 'pd_transfer';

	/** Согласие на маркетинговые рассылки */
	case Marketing = 'marketing';

	/**
	 * Возвращает человекочитаемое название типа согласия для UI.
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::PdProcessing      => 'Обработка персональных данных',
			self::PublicOffer       => 'Публичная оферта',
			self::OfferRead         => 'Ознакомление с публичной офертой',
			self::PdChildProcessing => 'Обработка ПД ребёнка',
			self::PdTransfer        => 'Передача ПД третьим лицам',
			self::Marketing         => 'Маркетинговые рассылки',
		};
	}
}
