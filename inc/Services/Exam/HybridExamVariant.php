<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Assessment\AssessmentDTO;
use Inc\DTO\Task\TaskCriteriaDTO;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Assessment\CriteriaMode;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Shared\SafeHtml;
use Inc\Services\Task\TaskMetaService;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Task\Checkers\NumericAnswerChecker;

final class HybridExamVariant {
	use \Inc\Shared\Traits\AnswerNormalizer;

	public function __construct(
		private readonly PostManager $posts,
		private readonly TermManager $terms,
		private readonly ExamFormatRegistry $formats = new ExamFormatRegistry(),
		private readonly TaskMetaService $taskMeta = new TaskMetaService(),
		private readonly ?\Inc\Managers\Assessment\AssessmentManager $assessments = null,
	) {}

	/**
	 * Собирает задания по позициям бланка с эталонами и критериями.
	 *
	 * @return array<int, array{task_id: int, max: int, answer: ?string, criteria: array}>
	 * @throws \InvalidArgumentException Если вариант нельзя использовать.
	 */
	public function tasks( AssessmentDTO $assessment, bool $withContent = false, ?AssessmentKind $kind = null ): array {
		$kind ??= $assessment->kind;
		$this->formats->checkAssignments( $kind, $assessment->subjectKey );
		$structure = $this->formats->hybridStructure( $kind, $assessment->subjectKey );
		$maxima = $structure['maxima'];
		$tasks = array();
		$seen = $errors = array();
		$slots = $this->assessments?->slotLayout( $assessment->id ) ?? array();
		$positions = $this->savedPositions( $assessment->taskIds, $slots );
		foreach ( $assessment->taskIds as $taskId ) {
			$post = $this->posts->get( $taskId );
			$belongs = null !== $post && ( PostTypeResolver::tasks( $assessment->subjectKey ) === $post->post_type
				|| ( PostTypeResolver::PROBLEMS_CPT === $post->post_type && $assessment->subjectKey === (string) $this->posts->getMeta( $taskId, PostMetaName::BankTaskSubject->value ) ) );
			if ( ! $belongs ) {
				$errors[] = sprintf( 'Задание ID %d отсутствует или относится к другому предмету.', $taskId );
				continue;
			}
			$terms = $this->terms->getPostTerms( $taskId, PostTypeResolver::getTaskTaxonomy( $assessment->subjectKey ) );
			$term  = reset( $terms );
			// Номер банковского задания редактируется в самом задании. Старый
			// вариант может хранить устаревший номер или вовсе его не хранить.
			$label = PostTypeResolver::PROBLEMS_CPT === $post->post_type
				? trim( (string) $this->posts->getMeta( $taskId, PostMetaName::BankTaskNumber->value ) )
				: trim( (string) ( $term->name ?? $assessment->taskNumbers[ $taskId ] ?? '' ) );
			if ( '' === $label && PostTypeResolver::PROBLEMS_CPT === $post->post_type ) {
				$label = (string) ( $positions[$taskId] ?? '' );
			}
			$number = ctype_digit( $label ) ? (int) $label : 0;
			if ( ! isset( $maxima[ $number ] ) ) {
				$errors[] = sprintf( 'У задания ID %d недопустимый номер для этого формата.', $taskId );
				continue;
			}
			if ( isset( $seen[ $number ] ) ) {
				$errors[] = sprintf( 'В варианте повторяется задание №%d.', $number );
				continue;
			}
			$seen[$number] = true;

			$meta = $this->posts->getMeta( $taskId, PostMetaName::Meta->value );
			$meta = is_array( $meta ) ? $meta : array();
			try {
				$tasks[ $number ] = $this->task(
					$taskId, $number, $meta,
					$maxima[ $number ], $structure['modes'][$number] ?? ( in_array( $number, $structure['online'], true ) ? 'numeric' : 'paper' )
				);
			} catch ( \InvalidArgumentException $error ) {
				$errors[] = $error->getMessage();
				continue;
			}
			if ( $withContent ) {
				$tasks[ $number ]['review_solution'] = array(
					'html' => SafeHtml::post( (string) ( $meta['solution_text'] ?? '' ) ),
					'code' => (string) ( $meta['task_code'] ?? '' ),
				);
				$tasks[ $number ]['condition_html'] = $this->taskMeta->getCombinedCondition( $meta );
				$tasks[ $number ]['files'] = array_merge( $this->taskMeta->getTaskFiles( $meta ), $this->taskMeta->getTaskMaterials( $meta ) );
			}
		}

		$missing = array_diff( array_keys( $maxima ), array_keys( $seen ) );
		if ( array() !== $missing ) {
			$errors[] = 'В варианте отсутствуют задания № ' . implode( ', ', $missing ) . '.';
		}
		if ( $errors ) {
			throw new \InvalidArgumentException( implode( ' ', $errors ) );
		}

		ksort( $tasks );
		return $tasks;
	}

	/** Вес из конфигурации номера; для старых задач без номера — согласованная позиция. */
	public function authoringWeights( array $taskIds, string $subjectKey, AssessmentKind $kind, array $slotLayout = array() ): array {
		$numbers = array();
		$points = array();
		$maxima = $this->formats->hybridStructure( $kind, $subjectKey )['maxima'];
		$positions = $this->savedPositions( $taskIds, $slotLayout );
		foreach ( $taskIds as $taskId ) {
			$terms = $this->terms->getPostTerms( $taskId, PostTypeResolver::getTaskTaxonomy( $subjectKey ) );
			$term = reset( $terms );
			$label = trim( (string) ( $term->name ?? '' ) );
			if ( '' === $label && $subjectKey === (string) $this->posts->getMeta( $taskId, PostMetaName::BankTaskSubject->value ) ) {
				$label = trim( (string) $this->posts->getMeta( $taskId, PostMetaName::BankTaskNumber->value ) );
				if ( '' === $label ) {
					$label = (string) ( $positions[$taskId] ?? '' );
				}
			}
			$number = ctype_digit( $label ) ? (int) $label : 0;
			if ( isset( $maxima[$number] ) ) {
				$numbers[$taskId] = (string) $number;
				$points[$taskId] = (float) $maxima[$number];
			}
		}
		return array( 'numbers' => $numbers, 'points' => $points );
	}

	/** Старые банковские задачи без номера: учитываем только согласованную раскладку варианта. */
	private function savedPositions( array $taskIds, array $slots ): array {
		$slots = array_values( array_map( 'intval', $slots ) );
		if ( array_values( array_filter( $slots ) ) !== array_values( array_map( 'intval', $taskIds ) ) ) {
			return array();
		}
		$positions = array();
		foreach ( $slots as $index => $id ) {
			if ( $id > 0 ) {
				$positions[$id] = $index + 1;
			}
		}
		return $positions;
	}

	private function task( int $taskId, int $number, array $meta, int $expected, string $mode ): array {
		$online = 'paper' !== $mode;
		if ( $online ) {
			$raw = $meta['task_answer'] ?? null;
			$answer = 'text' === $mode ? null : NumericAnswerChecker::normalize( $raw );
			// Краткий ответ может быть словом или последовательностью символов.
			// Для числового эталона сохраняем нормализацию дробей, для текста —
			// стандартные правила сравнения строк. Тип фиксируется в снимке.
			if ( null === $answer && ( is_string( $raw ) || is_int( $raw ) ) ) {
				$mode = 'text';
				$answer = self::normalizeStoredAnswer( (string) $raw );
			}
			if ( null === $answer || '' === $answer ) {
				throw new \InvalidArgumentException( sprintf( 'У задания №%d нет допустимого эталона (%s).', $number, 'text' === $mode ? 'текст' : 'число' ) );
			}
			return array( 'task_id' => $taskId, 'online' => $online, 'max' => $expected, 'answer' => $answer, 'answer_mode' => $mode, 'criteria' => array() );
		}

		$rubric = TaskCriteriaDTO::fromMeta( $meta );
		if ( CriteriaMode::Levels === $rubric->mode ) {
			$levels = array();
			foreach ( $rubric->levels() as $level ) {
				$label = is_array( $level ) ? trim( (string) ( $level['label'] ?? '' ) ) : '';
				$points = is_array( $level ) ? ( $level['max_points'] ?? null ) : null;
				if ( '' === $label || ! is_numeric( $points ) || floor( (float) $points ) !== (float) $points
					|| $points < 0 || $points > $expected || isset( $levels[(int) $points] ) ) {
					throw new \InvalidArgumentException( sprintf( 'У задания №%d некорректный или повторный уровень баллов.', $number ) );
				}
				$levels[(int) $points] = $label;
			}
			ksort( $levels );
			if ( array_keys( $levels ) !== range( 0, $expected ) ) {
				throw new \InvalidArgumentException( sprintf( 'У задания №%d нужны описания всех уровней от 0 до %d.', $number, $expected ) );
			}
			return array( 'task_id' => $taskId, 'online' => $online, 'max' => $expected, 'answer' => null, 'criteria' => array(), 'criteria_mode' => CriteriaMode::Levels->value, 'levels' => $levels );
		}
		$criteria = array();
		$maximum = 0;
		foreach ( $rubric->rows( null ) as $criterion ) {
			$points = $criterion['max_points'];
			if ( '' === trim( $criterion['label'] ) || $points < 1 || floor( $points ) !== $points ) {
				throw new \InvalidArgumentException( sprintf( 'У задания №%d есть некорректный критерий.', $number ) );
			}
			$maximum += (int) $points;
			$criteria[] = array( 'label' => $criterion['label'], 'max' => (int) $points );
		}
		if ( array() === $criteria || $maximum !== $expected ) {
			throw new \InvalidArgumentException( sprintf( 'У задания №%d сумма максимумов по критериям должна совпадать с весом задания (сейчас %d, требуется %d).', $number, $maximum, $expected ) );
		}

		return array( 'task_id' => $taskId, 'online' => $online, 'max' => $maximum, 'answer' => null, 'criteria' => $criteria, 'criteria_mode' => CriteriaMode::Sum->value );
	}
}
