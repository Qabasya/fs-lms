<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Exam\ExamAnswerMode;
use Inc\Enums\Exam\ExamDirection;

/** Настройка экзамена каталога. Все позиции и шкала задаются данными, а не кодом предмета. */
class SubjectExamProfileService {
	public function __construct(
		private readonly \Inc\Managers\Wp\TermManager $terms = new \Inc\Managers\Wp\TermManager(),
		private readonly \Inc\Repositories\OptionsRepositories\MetaBoxRepository $templates = new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(),
	) {}

	/** Номера берутся из каталога, способ ручной проверки — из привязки шаблона. */
	public function rows( string $key, array $profile ): array {
		$rows = array();
		foreach ( $this->terms->getAll( \Inc\Services\Subject\PostTypeResolver::getTaskTaxonomy( $key ) ) as $term ) {
			$number = (int) $term->name;
			if ( $number < 1 || ! ctype_digit( (string) $term->name ) ) {
				continue;
			}
			$unit = $profile['units'][$number - 1] ?? array();
			$assignment = $this->templates->getAssignment( $key, (string) $term->slug );
			$template = \Inc\Enums\Subject\TaskTemplate::fromDatabase( $assignment?->template_id );
			$rows[$number] = array(
				'paper' => $template->isFileAnswerShape(),
				'max' => $unit['max'] ?? 1,
				'mode' => $unit['mode'] ?? 'text',
				'label' => $template->label(),
			);
		}
		ksort( $rows );
		return $rows;
	}

	/** При смене шаблона старую шкалу нельзя автоматически считать утверждённой для нового состава. */
	public function checkAssignments( string $key, array $profile ): void {
		foreach ( $profile['units'] as $index => $unit ) {
			$number = $index + 1;
			$assignment = $this->templates->getAssignment( $key, (string) $number );
			if ( null === $assignment ) {
				continue;
			}
			$template = \Inc\Enums\Subject\TaskTemplate::fromDatabase( $assignment->template_id );
			if ( $template->isFileAnswerShape() !== ( ExamAnswerMode::Paper->value === $unit['mode'] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Изменился шаблон задания №%d. Проверьте и сохраните формат в разделе «Настройки → Экзамены».', $number ) );
			}
		}
	}

	public function unitsFromRows( string $key, array $profile, array $weights, array $modes ): string {
		$rows = $this->rows( $key, $profile );
		if ( ! $rows || array_keys( $rows ) !== range( 1, count( $rows ) ) ) {
			throw new \InvalidArgumentException( 'В каталоге нужны последовательные номера заданий, начиная с 1.' );
		}
		$lines = array();
		foreach ( $rows as $number => $row ) {
			$mode = $row['paper'] ? 'paper' : ( $modes[$number] ?? '' );
			$weight = $weights[$number] ?? '';
			if ( ! is_string( $weight ) || ! ctype_digit( $weight ) || ( ! $row['paper'] && ! in_array( $mode, array( 'text', 'numeric' ), true ) ) ) {
				throw new \InvalidArgumentException( 'Проверьте параметры задания №' . $number );
			}
			$lines[] = $mode . ' ' . $weight;
		}
		return implode( "\n", $lines );
	}

	/** Явная миграционная совместимость для уже существующих трёх каталогов. */
	public function defaults( string $subject ): array {
		return match ( $subject ) {
			'inf_ege' => array( 'kind' => AssessmentKind::EgeComputer->value ),
			'inf_oge' => array( 'kind' => AssessmentKind::OgeComputer->value ),
			'math_ege' => array(
				'kind' => AssessmentKind::EgeMathPaper->value, 'year' => PaperMathExamConfig::YEAR,
				'duration' => PaperMathExamConfig::DURATION,
				'units' => array_map( static fn ( int $number, int $max ): array => array(
					'mode' => $number <= 12 ? ExamAnswerMode::Numeric->value : ExamAnswerMode::Paper->value, 'max' => $max,
				), range( 1, 19 ), array_values( ( new PaperMathExamConfig() )->unitMaxScores() ) ),
				'scale' => array(),
			),
			default => array(),
		};
	}

	/** Форма: одна строка на номер, например «число 1», «текст 2», «бумага 4». */
	public function parse( string $type, int $year, int $duration, string $units, string $scale, string $subject, bool $enabled = false ): array {
		if ( '' === $type ) {
			return array();
		}
		if ( 'computer' === $type ) {
			$defaults = $this->defaults( $subject );
			if ( in_array( $defaults['kind'] ?? '', array( AssessmentKind::EgeComputer->value, AssessmentKind::OgeComputer->value ), true ) ) {
				return $defaults;
			}
			throw new \InvalidArgumentException( 'Компьютерная станция доступна только для существующих каталогов информатики.' );
		}
		$direction = ExamDirection::tryFrom( $type );
		if ( null === $direction || $year < 2000 || $year > 2100 || $duration < 1 || $duration > 600 ) {
			throw new \InvalidArgumentException( 'Укажите вид, год и длительность экзамена (1–600 минут).' );
		}
		$rows = preg_split( '/\R/u', trim( $units ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $rows || count( $rows ) > 100 ) {
			throw new \InvalidArgumentException( 'Укажите от 1 до 100 строк с заданиями.' );
		}
		$parsed = array();
		foreach ( $rows as $i => $line ) {
			if ( ! preg_match( '/^(число|текст|бумага|numeric|text|paper)\s+(\d{1,3})$/ui', trim( $line ), $m ) || (int) $m[2] < 1 ) {
				throw new \InvalidArgumentException( sprintf( 'Задание №%d: укажите способ ответа и целый положительный максимум, например «бумага 4».', $i + 1 ) );
			}
			$mode = match ( mb_strtolower( $m[1] ) ) {
				'число', 'numeric' => ExamAnswerMode::Numeric,
				'текст', 'text' => ExamAnswerMode::Text,
				default => ExamAnswerMode::Paper,
			};
			$parsed[] = array( 'mode' => $mode->value, 'max' => (int) $m[2] );
		}
		$primary = array_sum( array_column( $parsed, 'max' ) );
		if ( $primary > 300 ) {
			throw new \InvalidArgumentException( 'Сумма первичных баллов не должна превышать 300.' );
		}
		$values = array();
		if ( '' !== trim( $scale ) ) {
			$tokens = preg_split( '/[\s,;]+/u', trim( $scale ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( $tokens as $token ) {
				if ( ! ctype_digit( $token ) ) {
					throw new \InvalidArgumentException( 'В шкале допустимы только целые числа.' );
				}
				$values[] = (int) $token;
			}
			$minimum = ExamDirection::Oge === $direction ? 2 : 0;
			$maximum = ExamDirection::Oge === $direction ? 5 : 100;
			$sorted = $values;
			sort( $sorted, SORT_NUMERIC );
			if ( count( $values ) !== $primary + 1 || $sorted !== $values || $values[0] !== $minimum || end( $values ) !== $maximum ) {
				throw new \InvalidArgumentException( sprintf( 'Шкала должна содержать %d целых неубывающих значений от %d до %d (начиная с 0 первичных).', $primary + 1, $minimum, $maximum ) );
			}
		}
		if ( $enabled && ! $values ) {
			throw new \InvalidArgumentException( 'Перед разрешением проведения укажите утверждённую шкалу.' );
		}
		$kind = ExamDirection::Oge === $direction ? AssessmentKind::OgeHybrid : AssessmentKind::EgeHybrid;
		// Старому математическому каталогу не меняем внутренний ключ выполнения и снимков.
		if ( 'math_ege' === $subject && ExamDirection::Ege === $direction ) {
			$kind = AssessmentKind::EgeMathPaper;
		}
		return array( 'kind' => $kind->value, 'year' => $year, 'duration' => $duration, 'units' => $parsed, 'scale' => $values, 'enabled' => $enabled && ! empty( $values ) );
	}

	/** Imported profiles are validated like the admin form and never auto-enable on a different installation. */
	public function imported( mixed $profile, string $subject ): ?array {
		if ( null === $profile ) {
			return null;
		}
		if ( ! is_array( $profile ) ) {
			throw new \InvalidArgumentException( 'Некорректная конфигурация экзамена.' );
		}
		if ( ! $profile ) {
			return array();
		}
		$kind = AssessmentKind::tryFrom( (string) ( $profile['kind'] ?? '' ) );
		if ( ! $kind?->isExam() ) {
			throw new \InvalidArgumentException( 'Неизвестный вид экзамена.' );
		}
		if ( $kind->isHybridExam() ) {
			if ( ! is_array( $profile['units'] ?? null ) || ! is_array( $profile['scale'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Некорректная структура или шкала экзамена.' );
			}
			foreach ( $profile['units'] as $unit ) {
				if ( ! is_array( $unit ) || ! is_string( $unit['mode'] ?? null ) || null === ExamAnswerMode::tryFrom( $unit['mode'] ) || ! is_int( $unit['max'] ?? null ) ) {
					throw new \InvalidArgumentException( 'Некорректное задание в конфигурации.' );
				}
			}
		}
		$fields = $this->form( $profile );
		$result = $this->parse( $fields['type'], (int) $fields['year'], (int) $fields['duration'], $fields['units'], $fields['scale'], $subject );
		if ( ( $result['kind'] ?? null ) !== $kind->value ) {
			throw new \InvalidArgumentException( 'Формат конфигурации не соответствует предмету.' );
		}
		return $result;
	}

	/** Подготовка обычных полей формы для редактирования. */
	public function form( array $profile ): array {
		$kind = AssessmentKind::tryFrom( (string) ( $profile['kind'] ?? '' ) );
		$rows = array();
		foreach ( $profile['units'] ?? array() as $unit ) {
			$mode = match ( $unit['mode'] ?? '' ) {
				'numeric' => 'число', 'text' => 'текст', default => 'бумага',
			};
			$rows[] = $mode . ' ' . $unit['max'];
		}
		return array(
			'type' => $kind?->isStation() ? 'computer' : ( $kind?->examDirection()?->value ?? '' ),
			'year' => $profile['year'] ?? 2027, 'duration' => $profile['duration'] ?? 235,
			'enabled' => ! empty( $profile['enabled'] ),
			'units' => implode( "\n", $rows ), 'scale' => implode( ' ', $profile['scale'] ?? array() ),
		);
	}
}
