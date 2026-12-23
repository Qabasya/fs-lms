<?php

declare( strict_types=1 );

namespace Inc\Services\Shared;

use Inc\Repositories\OptionsRepositories\PluginConfigRepository;

/**
 * Единая точка чтения core-настроек «тестового окружения»:
 * FS_LMS_TEST_ENV, FS_LMS_OTP_BYPASS_CODE.
 *
 * Правило: константа из wp-config.php имеет приоритет над wp_options.
 * Ключи шифрования (FS_LMS_ENC_KEY / FS_LMS_HASH_SALT) читаются ТОЛЬКО
 * через defined() в PiiCryptoService. DaData-токен и ключи SmartCaptcha
 * переехали в свои модули (Inc\Modules\DaData / Inc\Modules\SmartCaptcha).
 */
readonly class PluginConfig {

	public function __construct(
		private PluginConfigRepository $repository,
	) {}

	public function isTestEnv(): bool {
		if ( defined( 'FS_LMS_TEST_ENV' ) ) {
			return true;
		}
		return (bool) ( $this->repository->get()['test_env'] ?? false );
	}

	public function otpBypassCode(): string {
		if ( defined( 'FS_LMS_OTP_BYPASS_CODE' ) ) {
			return (string) FS_LMS_OTP_BYPASS_CODE;
		}
		return (string) ( $this->repository->get()['otp_bypass_code'] ?? '' );
	}

	/**
	 * Белые IP (статический адрес сети, откуда подают заявки очно) — для них повышены IP-лимиты.
	 *
	 * Только константа `FS_LMS_TRUSTED_IPS` в wp-config.php, без опции в БД: адрес меняется
	 * редко, а правка из админки расширила бы круг тех, кто может ослабить защиту.
	 * Формат — точные адреса через запятую (или массив); маски подсетей не поддерживаются.
	 *
	 * @return string[]
	 */
	public function trustedIps(): array {
		if ( ! defined( 'FS_LMS_TRUSTED_IPS' ) ) {
			return array();
		}

		$raw  = FS_LMS_TRUSTED_IPS;
		$list = is_array( $raw ) ? $raw : explode( ',', (string) $raw );

		return array_values(
			array_filter(
			array_map( static fn( $ip ): string => trim( (string) $ip ), $list ),
			static fn( string $ip ): bool => false !== filter_var( $ip, FILTER_VALIDATE_IP )
			)
		);
	}

	/**
	 * Запрос пришёл из доверенной сети ({@see self::trustedIps()}) — заявку подают очно.
	 *
	 * @param string $ip IP клиента (с учётом доверенных прокси — {@see \Inc\Shared\Traits\RequestContextProvider})
	 */
	public function isTrustedIp( string $ip ): bool {
		return '' !== $ip && in_array( $ip, $this->trustedIps(), true );
	}

	/**
	 * Ссылка на форму записи на консультацию. Показывается в блоке «Показать
	 * ответ» у заданий, которые проверяет преподаватель: автоматического ответа
	 * у них нет ({@see \Inc\Enums\Subject\TaskTemplate::isFileAnswerShape()}).
	 * Пусто — блок не показывается вовсе.
	 */
	public function consultationUrl(): string {
		return (string) ( $this->repository->get()['consultation_url'] ?? '' );
	}

	/** Attachment ID логотипа кабинета; 0 — не задан. */
	public function brandLogoId(): int {
		return (int) ( $this->repository->get()['brand_logo_id'] ?? 0 );
	}

	/** URL логотипа кабинета; '' — не задан (фронт показывает дефолтный BrandMark). */
	public function brandLogoUrl(): string {
		$id = $this->brandLogoId();
		if ( $id <= 0 ) {
			return '';
		}

		$url = wp_get_attachment_image_url( $id, 'medium' );

		return $url ?: '';
	}

	/** Товар WooCommerce для экзамена класса (9 или 11); 0 — не задан. Один товар может обслуживать оба класса. */
	public function examProductId( int $grade ): int {
		$key = 9 === $grade ? 'exam_product_9' : 'exam_product_11';

		return max( 0, (int) ( $this->repository->get()[ $key ] ?? 0 ) );
	}

	/** Срок временной брони, мин: 5…120, по умолчанию 20. */
	public function examHoldMinutes(): int {
		return $this->bounded( 'exam_hold_minutes', 20, 5, 120 );
	}

	/** Одновременно активных броней с одного IP (по умолчанию 40: за общим адресом школы ~20 человек). */
	public function examIpActiveHoldsLimit(): int {
		return $this->bounded( 'exam_ip_active_holds', 40, 1, 10000 );
	}

	/** Созданий брони в час с одного IP. */
	public function examIpHourlyLimit(): int {
		return $this->bounded( 'exam_ip_hourly', 60, 1, 10000 );
	}

	/** Одновременно активных броней на источник-ссылку (школу). */
	public function examSourceActiveHoldsLimit(): int {
		return $this->bounded( 'exam_source_active_holds', 60, 1, 10000 );
	}

	/** Сколько дней хранятся данные гостей после завершения проведения. */
	public function examGuestRetentionDays(): int {
		return $this->bounded( 'exam_guest_retention_days', 365, 1, 3650 );
	}

	/** Сколько дней хранятся заявки без оплаты. */
	public function examUnpaidRetentionDays(): int {
		return $this->bounded( 'exam_unpaid_retention_days', 30, 1, 3650 );
	}

	/**
	 * Запасные контакты центра: работают, пока тема не подписалась на `fs_lms_center_contacts`.
	 *
	 * @return array{phone: string, email: string, hours: string, address: string}
	 */
	public function centerContactsFallback(): array {
		$data = $this->repository->get();

		return array(
			'phone'   => (string) ( $data['center_phone'] ?? '' ),
			'email'   => (string) ( $data['center_email'] ?? '' ),
			'hours'   => (string) ( $data['center_hours'] ?? '' ),
			'address' => (string) ( $data['center_address'] ?? '' ),
		);
	}

	/** Число из настроек, приведённое к границам; нечисловое — значение по умолчанию. */
	/**
	 * Дата и время экзамена по предмету для плитки «До экзамена»: `ключ предмета => ГГГГ-ММ-ДД ЧЧ:ММ` (местное время сайта).
	 * Некорректные записи отбрасываются.
	 *
	 * @return array<string, string>
	 */
	public function examDates(): array {
		$stored = $this->repository->get()['exam_dates'] ?? array();
		$dates  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $subjectKey => $value ) {
			$key  = (string) $subjectKey;
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', (string) $value );
			if ( '' !== $key && false !== $date && $date->format( 'Y-m-d H:i' ) === (string) $value ) {
				$dates[ $key ] = (string) $value;
			}
		}

		return $dates;
	}

	/** Ranking weights and attendance bonus; defaults preserve the original task-only score. */
	public function rankingSettings(): array {
		$stored   = $this->repository->get();
		$defaults = array(
			'practice'                 => 0.0,
			'independent'              => 1.0,
			'homework'                 => 1.0,
			'survey'                   => 1.0,
			'assessment'               => 1.0,
			'attendance_bonus'         => 0.0,
			'attendance_streak_length' => 3,
		);
		foreach ( $defaults as $key => $fallback ) {
			$value = $stored[ 'ranking_' . $key ] ?? $fallback;
			$max   = 'attendance_streak_length' === $key ? 100 : 1000;
			$min   = 'attendance_streak_length' === $key ? 2 : 0;
			if ( is_numeric( $value ) && is_finite( (float) $value ) && (float) $value >= $min && (float) $value <= $max ) {
				$defaults[ $key ] = 'attendance_streak_length' === $key ? (int) $value : round( (float) $value, 2 );
			}
		}
		return $defaults;
	}

	/** Предметы скрыты только от учеников; новые предметы по умолчанию доступны. */
	public function rankingHiddenSubjects(): array {
		$value = $this->repository->get()['ranking_hidden_subjects'] ?? array();
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/** ID физлиц, полностью исключённых из расчёта мест. */
	public function rankingExcludedStudents(): array {
		$value = $this->repository->get()['ranking_excluded_students'] ?? array();
		return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'intval', $value ), static fn( int $id ): bool => $id > 0 ) ) ) : array();
	}

	/** Subject policy; absent entries after migration are new and disabled. */
	public function rankingForSubject( string $subject ): array {
		$stored = $this->repository->get();
		if ( (int) $stored['ranking_subjects_version'] < 1 ) {
			return array_merge( $this->rankingSettings(), array(
				'enabled' => $this->isLearnerRankingVisible( $subject ),
				'excluded_students' => $this->rankingExcludedStudents(),
			) );
		}
		$defaults = array( 'enabled' => false, 'practice' => 0.0, 'independent' => 1.0, 'homework' => 1.0, 'survey' => 1.0, 'assessment' => 1.0, 'attendance_bonus' => 0.0, 'attendance_streak_length' => 3, 'excluded_students' => array(), 'revision' => 0, 'generation' => '' );
		$map = $stored['ranking_subjects'];
		$policy = is_array( $map ) && isset( $map[ $subject ] ) && is_array( $map[ $subject ] ) ? array_merge( $defaults, $map[ $subject ] ) : $defaults;
		$policy['excluded_students'] = $this->rankingExcludedStudents();
		return $policy;
	}

	/** Whether per-subject migration has completed. */
	public function usesSubjectRanking(): bool {
		return (int) $this->repository->get()['ranking_subjects_version'] >= 1;
	}

	public function isLearnerRankingVisible( string $subject ): bool {
		if ( $this->usesSubjectRanking() ) {
			return (bool) $this->rankingForSubject( $subject )['enabled'];
		}
		return ! in_array( $subject, $this->rankingHiddenSubjects(), true );
	}

	private function bounded( string $key, int $default, int $min, int $max ): int {
		$value = $this->repository->get()[ $key ] ?? $default;

		return max( $min, min( $max, is_numeric( $value ) ? (int) $value : $default ) );
	}

	public function isEncKeySet(): bool {
		return defined( 'FS_LMS_ENC_KEY' ) && '' !== FS_LMS_ENC_KEY;
	}

	public function isHashSaltSet(): bool {
		return defined( 'FS_LMS_HASH_SALT' ) && '' !== FS_LMS_HASH_SALT;
	}

	/**
	 * Payload для шаблона таба конфигурации.
	 * Для закрытых значений передаётся только признак наличия.
	 */
	public function coreViewState(): array {
		$testEnvInConfig = defined( 'FS_LMS_TEST_ENV' );
		$otpInConfig     = defined( 'FS_LMS_OTP_BYPASS_CODE' );

		return array(
			'test_env'        => array(
				'value'             => $this->isTestEnv(),
				'defined_in_config' => $testEnvInConfig,
				'editable'          => ! $testEnvInConfig,
			),
			'otp_bypass_code' => array(
				'configured'        => '' !== $this->otpBypassCode(),
				'defined_in_config' => $otpInConfig,
				'editable'          => ! $otpInConfig,
			),
			'enc_key_set'     => $this->isEncKeySet(),
			'hash_salt_set'   => $this->isHashSaltSet(),
		);
	}

	public function viewState(): array {
		return $this->coreViewState() + array(
			'brand_logo'      => array(
				'id'  => $this->brandLogoId(),
				'url' => $this->brandLogoUrl(),
			),
			'consultation_url' => $this->consultationUrl(),
			'ranking'          => $this->rankingSettings(),
			'exams'            => $this->examViewState(),
		);
	}

	/** Exam-only settings view; does not read unrelated secrets, branding or ranking. */
	public function examViewState(): array {
		return array(
			'product_9'            => $this->examProductId( 9 ),
			'product_11'           => $this->examProductId( 11 ),
			'hold_minutes'         => $this->examHoldMinutes(),
			'ip_active_holds'      => $this->examIpActiveHoldsLimit(),
			'ip_hourly'            => $this->examIpHourlyLimit(),
			'source_active_holds'  => $this->examSourceActiveHoldsLimit(),
			'guest_retention_days' => $this->examGuestRetentionDays(),
			'unpaid_retention_days' => $this->examUnpaidRetentionDays(),
			'dates'                => $this->examDates(),
			'contacts'             => $this->centerContactsFallback(),
		);
	}

}
