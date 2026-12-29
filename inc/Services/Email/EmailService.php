<?php

declare( strict_types=1 );

namespace Inc\Services\Email;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Log\Events\EmailSentEvent;
use Inc\Enums\Email\EmailTemplateType;
use Inc\Enums\Log\LogEvent;
use Inc\Managers\Person\UserManager;
use Inc\Services\Email\WpOptionsEmailTemplate;

/**
 * Class EmailService
 *
 * Отправляет письма через wp_mail(). Тексты писем — из стратегии WpOptionsEmailTemplate
 * (wp_options с fallback на PHP-шаблоны). EmailService не знает, откуда берутся тексты.
 *
 * @package Inc\Services
 *
 * ### Основные обязанности:
 *
 * 1. **Отправка email** — унифицированная отправка HTML-писем через wp_mail().
 * 2. **Типовые письма** — подготовка и отправка писем для конкретных ситуаций:
 *    - Логин и пароль для входа
 *    - OTP-код
 *
 * ### Архитектурная роль:
 *
 * Делегирует получение шаблонов писем WpOptionsEmailTemplate,
 * а данные пользователей — UserManager.
 * Не содержит бизнес-логики — только подготовка и отправка.
 */
readonly class EmailService {

	/**
	 * Конструктор сервиса.
	 *
	 * @param UserManager            $userManager Менеджер пользователей
	 * @param WpOptionsEmailTemplate $template    Провайдер шаблонов писем
	 */
	public function __construct(
		private UserManager             $userManager,
		private WpOptionsEmailTemplate  $template,
		private LogEventDispatcherInterface $logEvents,
	) {}

	/**
	 * Отправляет новому пользователю логин и пароль для входа.
	 *
	 * @param int    $userId   ID пользователя
	 * @param string $password Сгенерированный пароль в открытом виде
	 *
	 * @return bool
	 */
	public function sendWelcomeWithCredentials( int $userId, string $password, array $extraVars = [], ?int $personId = null ): bool {
		$user = $this->userManager->find( $userId );

		if ( null === $user ) {
			return false;
		}

		$t      = $this->template->get( EmailTemplateType::WelcomeWithCredentials, array_merge( array(
			'login'        => $user->user_login,
			'password'     => $password,
			'display_name' => $user->display_name,
			'login_url'    => wp_login_url(),
		), $extraVars ) );
		$result = $this->send( $user->user_email, $t->subject, $t->body );
		$this->logEvents->dispatch( LogEvent::EmailSent, new EmailSentEvent( get_current_user_id() ?: null, EmailTemplateType::WelcomeWithCredentials, $personId, $user->user_email, $result ) );
		return $result;
	}

	/**
	 * Уведомляет ученика об открытом доступе к курсу (открытая группа, Эпик 15).
	 *
	 * @param int    $userId      WP-пользователь ученика
	 * @param string $courseTitle Название курса
	 * @param int    $personId    ID лица (для журнала писем)
	 *
	 * @return bool
	 */
	public function sendCourseGranted( int $userId, string $courseTitle, ?int $personId = null ): bool {
		$user = $this->userManager->find( $userId );

		if ( null === $user ) {
			return false;
		}

		$t      = $this->template->get( EmailTemplateType::CourseGranted, array(
			'display_name' => $user->display_name,
			'course_title' => $courseTitle,
			'profile_url'  => \Inc\Enums\Wp\PageRoutes::UserProfile->url(),
		) );
		$result = $this->send( $user->user_email, $t->subject, $t->body );
		$this->logEvents->dispatch( LogEvent::EmailSent, new EmailSentEvent( get_current_user_id() ?: null, EmailTemplateType::CourseGranted, $personId, $user->user_email, $result ) );
		return $result;
	}

	/**
	 * Отправляет OTP-код для подтверждения email.
	 *
	 * @param string $email Email получателя
	 * @param string $code  6-значный OTP-код
	 *
	 * @return bool
	 */
	public function sendOtpCode( string $email, string $code, ?int $personId = null ): bool {
		$t      = $this->template->get( EmailTemplateType::OtpCode, array( 'code' => $code ) );
		$result = $this->send( $email, $t->subject, $t->body );
		$this->logEvents->dispatch( LogEvent::EmailSent, new EmailSentEvent( null, EmailTemplateType::OtpCode, $personId, $email, $result ) );
		return $result;
	}

	/** Send the school its registration link and record the transport result. */
	public function sendExamInvitation( string $email, string $eventTitle, string $teacher, int $grade, string $url ): bool {
		$template = $this->template->get( EmailTemplateType::ExamInvitation, array(
			'event_title' => $eventTitle, 'teacher_name' => $teacher, 'grade' => $grade, 'signup_url' => $url,
		) );
		$result = $this->send( $email, $template->subject, $template->body );
		$this->logEvents->dispatch( LogEvent::EmailSent, new EmailSentEvent( get_current_user_id() ?: null, EmailTemplateType::ExamInvitation, null, $email, $result ) );
		return $result;
	}

	/**
	 * Базовый метод отправки письма через wp_mail().
	 *
	 * @param string $to      Email получателя
	 * @param string $subject Тема письма
	 * @param string $body    HTML-тело письма
	 *
	 * @return bool
	 */
	private function send( string $to, string $subject, string $body ): bool {
		// wp_mail() — встроенная функция WordPress для отправки email
		return wp_mail(
			$to,
			$subject,
			$body,
			// Content-Type: text/html — указывает, что письмо в HTML-формате
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}
}
