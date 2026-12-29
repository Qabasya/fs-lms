<?php
/**
 * Валидатор варианта проведения (работа-станция).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Managers\Assessment\AssessmentManager;
use Inc\Shared\CodedException;
use Inc\Enums\Log\ErrorCode;

/**
 * Валидатор варианта проведения (работа-станция).
 *
 * Вариант проведения — опубликованная работа формата станции, полная и подходящая
 * предмету проведения.
 *
 * @package Inc\Services\Exam
 */
class ExamVariantPolicy {

	/** Получает менеджер работ и форматы экзаменов для проверки варианта перед использованием в проведении. */
	public function __construct(
		private readonly AssessmentManager $assessments,
		private readonly ExamFormatRegistry $formats,
		private readonly HybridExamVariant $hybridExam,
	) {}

	/**
	 * Проверка варианта. Возвращает `null` если годится, иначе текст причины отказа.
	 *
	 * @param int    $assessmentId ID варианта (работы)
	 * @param string $subjectKey   Ключ предмета проведения
	 *
	 * @return string|null Причина отказа или `null` если вариант годится
	 */
	public function check( int $assessmentId, string $subjectKey, bool $requirePublished = true ): ?string {
		$assessment = $this->assessments->get( $assessmentId );

		if ( null === $assessment ) {
			return 'Вариант не найден.';
		}

		if ( $assessment->subjectKey !== $subjectKey ) {
			return 'Вариант относится к другому предмету.';
		}

		if ( $assessment->kind->isHybridExam() ) {
			if ( $requirePublished && 'publish' !== $assessment->status ) {
				return 'Вариант не опубликован.';
			}
			try {
				$this->hybridExam->tasks( $assessment );
			} catch ( \InvalidArgumentException $exception ) {
				return $exception->getMessage();
			}
			return null === $this->formats->for( $assessment->kind, $assessment->subjectKey )
				? 'Не настроена шкала перевода баллов. Укажите её в «Настройки → Экзамены» либо включите тестовое окружение для проверки.'
				: ( $this->formats->canConductHybrid( $assessment->kind, $assessment->subjectKey ) ? null : 'Гибридный экзамен не разрешён для проведения: проверьте настройки предмета и шкалу.' );
		}

		if ( ! $assessment->kind->isStation() ) {
			return 'Для проведения подходит только работа формата экзамена.';
		}

		if ( null === $this->formats->for( $assessment->kind, $assessment->subjectKey ) ) {
			return 'Формат экзамена недоступен: модуль экзаменов выключен.';
		}

		if ( $requirePublished && 'publish' !== $assessment->status ) {
			return 'Вариант не опубликован.';
		}

		// Число и номера заданий не проверяем: в варианте может быть несколько заданий одного номера.
		// Пустой вариант проводить нельзя — попытке нечего показывать.
		if ( array() === $assessment->taskIds ) {
			return 'В варианте нет заданий.';
		}

		return null;
	}

	/** Internal snapshot payload for paper variants; never expose it in event or session view DTOs. */
	public function paperTasksForSnapshot( \Inc\DTO\Assessment\AssessmentDTO $assessment ): array {
		return $assessment->kind->isHybridExam() ? $this->hybridExam->tasks( $assessment, true ) : array();
	}

	/**
	 * Проверка с выбросом исключения при ошибке.
	 *
	 * @param int    $assessmentId ID варианта
	 * @param string $subjectKey   Ключ предмета
	 *
	 * @throws CodedException Вариант не соответствует требованиям проведения (`ExamState`).
	 */
	public function assert( int $assessmentId, string $subjectKey ): void {
		$reason = $this->check( $assessmentId, $subjectKey );

		if ( null !== $reason ) {
			throw new CodedException( ErrorCode::ExamState, $reason );
		}
	}

	/**
	 * Список опубликованных годных вариантов предмета.
	 *
	 * Нужен банку вариантов в календаре (этап 4.2).
	 *
	 * @param string $subjectKey Ключ предмета
	 *
	 * @return array[] Массив вариантов: `{id: int, title: string, kind: string, direction: string, duration_minutes: int, public: bool}`
	 */
	public function listForSubject( string $subjectKey ): array {
		return $this->catalogForSubject( $subjectKey )['variants'];
	}

	/** Доступные варианты и причины отказа для остальных экзаменационных работ. */
	public function catalogForSubject( string $subjectKey ): array {
		$assessments = $this->assessments->getBankBySubject( $subjectKey );
		$variants    = array();
		$unavailable = array();

		foreach ( $assessments as $assessment ) {
			if ( ! $assessment->kind->isExam() ) {
				continue;
			}

			$reason = $this->check( $assessment->id, $subjectKey );
			if ( null !== $reason ) {
				$unavailable[] = array( 'id' => $assessment->id, 'title' => $assessment->title, 'reason' => $reason );
				continue;
			}

			$format     = $this->formats->for( $assessment->kind, $assessment->subjectKey );
			$variants[] = array(
				'id'               => $assessment->id,
				'title'            => $assessment->title,
				'kind'             => $assessment->kind->value,
				'hybrid'           => $assessment->kind->isHybridExam(),
				'direction'        => $format?->direction->value ?? '',
				'duration_minutes' => $format->durationMinutes ?? 0,
				// Вариант уже открыт свободно (публичный экзамен с решениями): форма сеанса предупреждает. Модуль ядру не известен — только фильтр.
				'public'           => (bool) apply_filters( \Inc\Controllers\Pages\AssessmentPageController::PUBLIC_ACCESS_FILTER, false, $assessment ),
			);
		}

		return array( 'variants' => $variants, 'unavailable_variants' => $unavailable );
	}
}
