<?php
/**
 * Чек-лист готовности к запуску гостевой записи (этап 11a.6.5).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamEventDTO;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Managers\Woo\WooCommerceManager;
use Inc\Services\Person\ConsentService;
use Inc\Services\Shared\CenterContactsService;
use Inc\Services\Shared\PluginConfig;

/**
 * Чек-лист готовности к запуску гостевой записи (этап 11a.6.5).
 *
 * Публикация и правка проведения с включённой «Записью гостей» блокируются, пока в списке есть непройденный пункт
 * ({@see self::isReady()}). Фиктивные значения вместо недостающих настроек не подставляются: пункт либо пройден, либо нет.
 * Проведение без гостей чек-листу не подчиняется.
 */
class ExamLaunchChecklist {

	/** Согласия, без которых гостевая форма не работает. */
	private const REQUIRED_CONSENTS = array( 'pd_processing', 'pd_transfer' );

	/** Получает текущую конфигурацию, согласия и внешние зависимости для проверки готовности гостевой записи. */
	public function __construct(
		private readonly WooCommerceManager $woo,
		private readonly PluginConfig $config,
		private readonly RoomRepository $rooms,
		private readonly ExamSessionRepository $sessions,
		private readonly ConsentService $consents,
		private readonly CenterContactsService $contacts,
		private readonly ExamNotificationComposer $composer,
		private readonly AssessmentManager $assessments,
		private readonly ExamFormatRegistry $formats,
	) {}

	/**
	 * Готовит проверки готовности инфраструктуры и выбранного проведения к запуску.
	 *
	 * @return list<array{key: string, label: string, ok: bool, hint: string}>
	 */
	public function check( ?ExamEventDTO $event = null ): array {
		$wooActive = $this->woo->isActive();

		return array(
			$this->item( 'woo', 'WooCommerce активен', $wooActive, 'Включите WooCommerce.' ),
			$this->productItem( $wooActive, $event ),
			$this->roomsItem( $event ),
			$this->contactsItem(),
			$this->consentsItem(),
			$this->limitsItem(),
			$this->item( 'recipients', 'Есть получатели уведомлений об оплатах', array() !== $this->composer->paymentRecipients(), 'Назначьте администратора платформы.' ),
		);
	}

	/**
	 * Требует успешного результата всех текущих проверок готовности гостевой записи.
	 */
	public function isReady( ?ExamEventDTO $event = null ): bool {
		foreach ( $this->check( $event ) as $item ) {
			if ( ! $item['ok'] ) {
				return false;
			}
		}

		return true;
	}

	/** Непройденные пункты одной строкой — для текста отказа. */
	public function failedSummary( ?ExamEventDTO $event = null ): string {
		$hints = array();
		foreach ( $this->check( $event ) as $item ) {
			if ( ! $item['ok'] ) {
				$hints[] = $item['hint'];
			}
		}

		return implode( ' ', $hints );
	}

	/**
	 * Готовит единый формат пункта проверки с пояснением отказа.
	 *
	 * @return array{key: string, label: string, ok: bool, hint: string}
	 */
	private function item( string $key, string $label, bool $ok, string $hint ): array {
		return array(
			'key'   => $key,
			'label' => $label,
			'ok'    => $ok,
			'hint'  => $ok ? '' : $hint,
		);
	}

	/** Товар для класса направления: задан, существует, виртуальный, доступен к покупке, цена > 0. */
	private function productItem( bool $wooActive, ?ExamEventDTO $event ): array {
		$label = 'Товар экзамена задан и доступен к покупке';
		$hint  = 'Выберите товар экзамена в настройках.';
		if ( ! $wooActive ) {
			return $this->item( 'product', $label, false, $hint );
		}

		// Класс направления известен — нужен товар этого класса; неизвестен (вариантов ещё нет) — достаточно товара хотя бы для одного класса.
		$grades = $this->grades( $event );
		if ( array() === $grades ) {
			$ok = $this->productUsable( 9 ) || $this->productUsable( 11 );
		} else {
			$ok = true;
			foreach ( $grades as $grade ) {
				$ok = $ok && $this->productUsable( $grade );
			}
		}

		return $this->item( 'product', $label, $ok, $hint );
	}

	/**
	 * Проверяет виртуальный доступный товар с положительной ценой для класса аудитории.
	 */
	private function productUsable( int $grade ): bool {
		$product = $this->woo->product( $this->config->examProductId( $grade ) );

		return null !== $product && $product['virtual'] && $product['purchasable'] && (float) $product['price'] > 0.0;
	}

	/**
	 * Классы проведения (9/11) по направлению вариантов его сеансов и основного варианта; неизвестны — пусто.
	 *
	 * @return list<int>
	 */
	private function grades( ?ExamEventDTO $event ): array {
		if ( null === $event ) {
			return array();
		}

		$ids = array( (int) $event->defaultAssessmentId );
		foreach ( $this->sessions->findByEvent( $event->id ) as $session ) {
			$ids = array_merge( $ids, $session->assessmentIds() );
		}

		$grades = array();
		foreach ( array_unique( array_filter( $ids ) ) as $assessmentId ) {
			$assessment = $this->assessments->get( $assessmentId );
			$format     = null !== $assessment ? $this->formats->for( $assessment->kind, $assessment->subjectKey ) : null;
			if ( null !== $format ) {
				$grades[ $format->direction->grade() ] = true;
			}
		}

		return array_keys( $grades );
	}

	/**
	 * Проверяет вместимость кабинетов назначенных сеансов; без проведения проверка нейтральна.
	 */
	private function roomsItem( ?ExamEventDTO $event ): array {
		$label = 'У кабинетов сеансов указана вместимость';
		if ( null === $event ) {
			return $this->item( 'rooms', $label, true, '' );
		}

		foreach ( $this->sessions->findByEvent( $event->id ) as $session ) {
			$room = $this->rooms->find( $session->roomId );
			if ( null === $room || $room->seats <= 0 ) {
				return $this->item( 'rooms', $label, false, sprintf( 'Укажите вместимость кабинета %s.', $room->name ?? '' ) );
			}
		}

		return $this->item( 'rooms', $label, true, '' );
	}

	/**
	 * Проверяет наличие телефона и адреса центра для гостевых страниц.
	 */
	private function contactsItem(): array {
		$contacts = $this->contacts->get();
		$ok       = '' !== $contacts['phone'] && '' !== trim( $contacts['city'] . $contacts['street'] );

		return $this->item( 'contacts', 'Заполнены контакты центра', $ok, 'Заполните контакты центра.' );
	}

	/**
	 * Проверяет опубликованные страницы всех обязательных типов согласия.
	 */
	private function consentsItem(): array {
		$ok = true;
		foreach ( self::REQUIRED_CONSENTS as $type ) {
			$ok = $ok && null !== $this->consents->getPageForType( $type );
		}

		return $this->item( 'consents', 'Созданы страницы согласий', $ok, 'Создайте страницу согласия.' );
	}

	/**
	 * Проверяет допустимые сроки брони и положительные лимиты гостевых заявок.
	 */
	private function limitsItem(): array {
		$hold = $this->config->examHoldMinutes();
		$ok   = $hold >= 5 && $hold <= 120
			&& $this->config->examIpActiveHoldsLimit() >= 1 && $this->config->examIpHourlyLimit() >= 1 && $this->config->examSourceActiveHoldsLimit() >= 1;

		return $this->item( 'limits', 'Срок брони и лимиты в допустимых границах', $ok, 'Проверьте срок брони и лимиты.' );
	}
}
