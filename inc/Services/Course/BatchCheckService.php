<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\BatchCheckResultDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Wp\PostManager;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Shared\Traits\AnswerNormalizer;
use Inc\Services\Task\CompositeSubItemResolver;
use Inc\Services\Task\CorrectAnswerResolver;
use Inc\Services\Task\TaskCheckerRegistry;
use Inc\Services\Template\TemplateResolver;

/**
 * Class BatchCheckService
 *
 * Пакетная авто-проверка набора ответов (работа / экзамен).
 * Эталонные ответы не покидают сервер — только вердикт и баллы; исключение —
 * choice-задачи: id правильных опций кладутся в perTask['correctOptionIds'],
 * это уже после факта сдачи (экран результатов подсвечивает варианты, не
 * черновик), см. {@see CorrectAnswerResolver::choiceCorrectIds()}.
 *
 * @package Inc\Services\Course
 */
class BatchCheckService {

	use AnswerNormalizer;

	public function __construct(
		private readonly PostManager              $posts,
		private readonly TemplateResolver         $resolver,
		private readonly TaskCheckerRegistry      $checkers,
		private readonly CompositeSubItemResolver $subItems,
		private readonly CorrectAnswerResolver    $correctAnswers,
	) {}

	public function isFileOnlyTask( int $taskId ): bool {
		$post = $this->posts->get( $taskId );

		return null !== $post && $this->resolver->resolveEnum( $post )->isFileOnlyAnswer();
	}

	/** Only answer shapes supported by the practice player, resolved on the server. */
	public function practiceTemplate( int $taskId ): ?TaskTemplate {
		$post = $this->posts->get( $taskId );
		if ( null === $post ) {
			return null;
		}
		$template = $this->resolver->resolveEnum( $post );
		return $template->needsManualReview() || ( $template->allowsInlineCheck() && ! $template->isSurveyOnly() && $this->checkers->has( $template ) ) ? $template : null;
	}

	public function hasPracticeAnswer( TaskTemplate $template, mixed $answer ): bool {
		if ( $template->hasCodeField() && is_array( $answer ) ) {
			$answer = $answer[ $template->isCodeOnlyAnswer() ? 'code' : 'text' ] ?? '';
		}
		if ( ! is_array( $answer ) ) {
			return is_scalar( $answer ) && '' !== trim( (string) $answer );
		}
		return array() !== array_filter( $answer, static fn( $value ): bool => is_scalar( $value ) && '' !== trim( (string) $value ) );
	}

	/**
	 * Проверяет набор ответов ученика.
	 *
	 * @param array<int, mixed>      $taskAnswers      task_id => ответ ученика
	 * @param array<int|string, float> $taskPoints     task_id (или "taskId:key") => баллов (пусто → вес 1)
	 * @param AssessmentKind|null    $kind             Тип экзамена; если передан и expandsComposites() — разворачивает составные шаблоны.
	 */
	public function check( array $taskAnswers, array $taskPoints = array(), ?AssessmentKind $kind = null ): BatchCheckResultDTO {
		$perTask          = array();
		$correctCount     = 0;
		$totalCount       = 0;
		$weightedScore    = 0.0;
		$maxWeightedScore = 0.0;
		$hasManual        = false;

		$expandComposites = $kind && $kind->expandsComposites();

		foreach ( $taskAnswers as $taskId => $answer ) {
			$taskId = (int) $taskId;

			$post = $this->posts->get( $taskId );
			if ( ! $post ) {
				$hasManual = true;
				++$totalCount;
				$missingWeight      = (float) ( $taskPoints[ $taskId ] ?? 1.0 );
				$maxWeightedScore  += $missingWeight;
				$perTask[ $taskId ] = array(
					'verdict'  => 'pending',
					'score'    => 0.0,
					'maxScore' => $missingWeight,
				);
				continue;
			}

			$template = $this->resolver->resolveEnum( $post );
			$meta     = $this->posts->getMeta( $post->ID, PostMetaName::Meta->value );
			$metaArr  = is_array( $meta ) ? $meta : array();

			// Разворот составного шаблона (ThreeInOne → 19 / 20 / 21) в режиме ЕГЭ.
			// Какие именно подпункты берёт запись — решает CompositeSubItemResolver:
			// запись, помеченная номером одного из них, отвечает только за свой номер.
			$subItems = $expandComposites ? $this->subItems->forPost( $post ) : array();

			if ( ! empty( $subItems ) ) {
				$studentAnswers = is_array( $answer ) ? $answer : array();
				foreach ( $subItems as $sub ) {
					$subKey       = "{$taskId}:{$sub['key']}";
					// Вес под-задания: точечный ("taskId:key"), иначе — общий вес слота
					// (task_points[taskId]), иначе — 1 (задача 3: единое поле балла на весь Triple).
					$subWeight    = (float) ( $taskPoints[ $subKey ] ?? $taskPoints[ $taskId ] ?? 1.0 );
					$subAnswer    = (string) ( $studentAnswers[ $sub['key'] ] ?? '' );
					$correctAnswer = (string) ( $metaArr[ $sub['answer_field'] ] ?? '' );

					++$totalCount;
					$maxWeightedScore += $subWeight;

					// Та же нормализация, что у чекеров (Tasks.md, п. 4): регистр и
					// любые пробелы в сверке не участвуют.
					$isCorrect = '' !== $correctAnswer
						&& self::normalizeAnswer( $subAnswer ) === self::normalizeStoredAnswer( $correctAnswer );
					$earned    = $isCorrect ? $subWeight : 0.0;

					if ( $isCorrect ) {
						++$correctCount;
					}
					$weightedScore += $earned;

					$perTask[ $subKey ] = array(
						'verdict'  => $isCorrect ? 'correct' : 'incorrect',
						'score'    => $earned,
						'maxScore' => $subWeight,
					);
				}
				continue;
			}

			// Обычная задача — через TaskCheckerRegistry.
			$weight = isset( $taskPoints[ $taskId ] ) ? (float) $taskPoints[ $taskId ] : 1.0;
			++$totalCount;
			$maxWeightedScore += $weight;

			$checker = $this->checkers->get( $template );
			if ( null === $checker ) {
				$unanswered = null === $kind && $template->isFileOnlyAnswer() && '' === $answer;
				$hasManual = $hasManual || ! $unanswered;
				$perTask[ $taskId ] = array(
					'verdict'  => $unanswered ? 'incorrect' : 'pending',
					'score'    => 0.0,
					'maxScore' => $weight,
				);
				continue;
			}

			$result = $checker->check( $metaArr, $answer );
			$earned = $result->isCorrect ? $weight : round( $result->score / max( $result->maxScore, 1.0 ) * $weight, 2 );

			if ( $result->isCorrect ) {
				++$correctCount;
			}
			$weightedScore += $earned;

			$perTask[ $taskId ] = array(
				'verdict'  => $result->isCorrect ? 'correct' : 'incorrect',
				'score'    => $earned,
				'maxScore' => $weight,
			);

			if ( TaskTemplate::Choice === $template ) {
				$perTask[ $taskId ]['correctOptionIds'] = $this->correctAnswers->choiceCorrectIds( $taskId );
			}
		}

		return new BatchCheckResultDTO(
			perTask          : $perTask,
			correctCount     : $correctCount,
			totalCount       : $totalCount,
			weightedScore    : $weightedScore,
			maxWeightedScore : $maxWeightedScore,
			hasManual        : $hasManual,
		);
	}
}
