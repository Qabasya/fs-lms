<?php

declare( strict_types=1 );

namespace Inc\Enums\Subject;

use Inc\MetaBoxes\Templates\AlternativeConditionsTemplate;
use Inc\MetaBoxes\Templates\AudioTaskTemplate;
use Inc\MetaBoxes\Templates\ChoiceTaskTemplate;
use Inc\MetaBoxes\Templates\CodeTaskTemplate;
use Inc\MetaBoxes\Templates\DragFillTaskTemplate;
use Inc\MetaBoxes\Templates\FileAnswerTaskTemplate;
use Inc\MetaBoxes\Templates\FileCodeTaskTemplate;
use Inc\MetaBoxes\Templates\FileTaskTemplate;
use Inc\MetaBoxes\Templates\FillTaskTemplate;
use Inc\MetaBoxes\Templates\MatchingTaskTemplate;
use Inc\MetaBoxes\Templates\OrderingTaskTemplate;
use Inc\MetaBoxes\Templates\RoboTaskTemplate;
use Inc\MetaBoxes\Templates\StandardTaskTemplate;
use Inc\MetaBoxes\Templates\TaskTextSolution;
use Inc\MetaBoxes\Templates\ThreeInOneTemplate;

/**
 * Enum TaskTemplate
 *
 * Перечисление доступных типов шаблонов заданий.
 * Используется для типобезопасного управления шаблонами метабоксов.
 *
 * Каждый кейс содержит:
 * - Строковое значение (ID шаблона) — хранится в БД
 * - Метод class() — возвращает FQCN класса для динамического создания
 * - Метод label() — человекочитаемое название для UI
 *
 * @package Inc\Enums
 */
enum TaskTemplate: string {
	/**
	 * Стандартное задание с одним условием.
	 */
	case Standard = 'standard_task';

	/**
	 * Задание "Три в одном" (для ЕГЭ 19-21).
	 */
	case Triple = 'triple_task';

	case Code        = 'code_task';
	case FileCode    = 'file_code_task';
	case File        = 'file_task';
	case TextSolution = 'text_task';

	/** Выбор варианта ответа (radio / checkbox). */
	case Choice   = 'choice_task';

	/** Сопоставление пар (drag-n-drop). */
	case Matching = 'matching_task';

	/** Сортировка элементов (drag-n-drop). */
	case Ordering = 'ordering_task';

	/** Пропуски в тексте. */
	case Fill     = 'fill_task';

	/** Перетаскивание пропусков: плитки в слоты формулы, группы слотов — порядок неважен. */
	case DragFill = 'drag_fill_task';

	/** Аудио-плеер + текстовый ответ. */
	case Audio    = 'audio_task';

	/**
	 * Развёрнутый ответ (Эпик 13, D16): ученик прикладывает файлы (фото/pdf/pptx/py)
	 * и/или пишет текст; проверка ТОЛЬКО ручная (чекер не регистрируется).
	 * Кейсы: ЕГЭ математика ч.2, ОГЭ информатика №13/№15.
	 */
	case FileAnswer = 'file_answer_task';

	/**
	 * Два условия на выбор — один пост, ученик решает один из двух вариантов
	 * (ОГЭ информатика №13: 13.1 «презентация» / 13.2 «текстовый документ»).
	 * Ответ — файл, проверка только ручная (как FileAnswer). Один пост вместо
	 * двух отдельных — чтобы таксономический номер оставался целым (см.
	 * докблок AlternativeConditionsTemplate).
	 */
	case AlternativeConditions = 'alternative_conditions_task';

	/**
	 * Задание Робо (Робототехника): поля ответа нет — ученик отправляет
	 * преподавателю код, проверка только ручная (чекер не регистрируется).
	 */
	case Robo = 'robo_task';

	/**
	 * Умный конструктор Enum с фолбеком на Standard.
	 *
	 * Если в БД сохранён ID шаблона, которого нет в списке
	 * (например, кастомный шаблон номера), приводим его к Standard,
	 * чтобы не ломать интерфейс.
	 *
	 * @param string|null $value Строковое значение из БД
	 *
	 * @return self Соответствующий кейс или Standard по умолчанию
	 */
	public static function fromDatabase( ?string $value ): self {
		// Если значение пустое — возвращаем Standard
		if ( ! $value ) {
			return self::Standard;
		}

		// Пытаемся найти точное совпадение
		$tryCase = self::tryFrom( $value );

		if ( $tryCase ) {
			return $tryCase;
		}

		// Неизвестный id (в т.ч. удалённый common_standard_task из старых экспортов) — Standard
		return self::Standard;
	}

	/**
	 * Возвращает FQCN (полное имя класса) шаблона.
	 *
	 * Используется для динамического создания экземпляра шаблона
	 * через new $className() или Reflection.
	 *
	 * @return string Полное имя класса шаблона
	 */
	public function class(): string {
		return match ( $this ) {
			self::Standard => StandardTaskTemplate::class,
			self::Triple => ThreeInOneTemplate::class,

			self::Code        => CodeTaskTemplate::class,
			self::FileCode    => FileCodeTaskTemplate::class,
			self::File        => FileTaskTemplate::class,
			self::TextSolution => TaskTextSolution::class,
			self::Choice   => ChoiceTaskTemplate::class,
			self::Matching => MatchingTaskTemplate::class,
			self::Ordering => OrderingTaskTemplate::class,
			self::Fill     => FillTaskTemplate::class,
			self::DragFill => DragFillTaskTemplate::class,
			self::Audio    => AudioTaskTemplate::class,
			self::FileAnswer => FileAnswerTaskTemplate::class,
			self::AlternativeConditions => AlternativeConditionsTemplate::class,
			self::Robo => RoboTaskTemplate::class,
		};
	}

	/**
	 * Возвращает человекочитаемое название шаблона для boilerplate.
	 *
	 * Используется в выпадающих списках и метках интерфейса.
	 *
	 * @return string Название шаблона
	 */
	public function label(): string {
		return match ( $this ) {
			self::Standard     => 'Стандартное задание',
			self::Triple       => 'Три в одном (ЕГЭ 19-21)',
			self::Code         => 'Задание с кодом',
			self::FileCode     => 'Задание с файлом и кодом',
			self::File         => 'Задание с файлом',
			self::TextSolution => 'Задание с решением',
			self::Choice       => 'Выбор варианта ответа',
			self::Matching     => 'Сопоставление',
			self::Ordering     => 'Сортировка',
			self::Fill         => 'Пропуски в тексте',
			self::DragFill     => 'Перетаскивание пропусков',
			self::Audio        => 'Задание с аудио',
			self::FileAnswer   => 'Развёрнутый ответ (файл, ручная проверка)',
			self::AlternativeConditions => 'Два условия на выбор (ОГЭ №13)',
			self::Robo         => 'Задание Робо (код преподавателю)',
		};
	}

	/**
	 * Ответ — файл (+опционально текст), проверка ТОЛЬКО ручная: нет чекера в
	 * `TaskCheckerRegistry`, нет строки `task_answer`, есть поле `task_materials`.
	 * Единая точка вместо разбросанных по коду `=== TaskTemplate::FileAnswer` —
	 * `AlternativeConditions` («Два условия на выбор», ОГЭ №13) устроен так же,
	 * просто с двумя условиями вместо одного (см. докблок класса шаблона).
	 * Используется станцией (`kege/exam.php`, тип ответа «файл»), générique-флоу
	 * попытки (`attempt-question.php`), листами результатов
	 * (`AttemptResultService`/`WorkDetailService`) и `AttemptTaskViewBuilder`
	 * (откуда брать материалы — `task_materials`, а не файловые LinkField-поля).
	 */
	public function isFileAnswerShape(): bool {
		return match ( $this ) {
			self::FileAnswer, self::AlternativeConditions => true,
			default => false,
		};
	}

	/** В ОГЭ №13 результат работы ученика — файл презентации или документа. */
	public function isFileOnlyAnswer(): bool {
		return self::AlternativeConditions === $this;
	}

	/**
	 * «Опросный» шаблон — вопрос с готовыми вариантами или перетаскиванием (выбор, сопоставление, сортировка, пропуски,
	 * перетаскивание пропусков): разрешён только в работах типа «Опрос» ({@see \Inc\Enums\Course\WorkType::allowedTemplates()}).
	 * Новый шаблон по умолчанию не опросный: добавить его сюда нужно сознательно.
	 */
	public function isSurveyOnly(): bool {
		return match ( $this ) {
			self::Choice, self::Matching, self::Ordering, self::Fill, self::DragFill => true,
			default => false,
		};
	}

	/**
	 * Можно ли проверить ответ кнопкой «Проверить ответ» внутри работы, до сдачи.
	 *
	 * Только текстовые ответы с автопроверкой: выбор варианта, сопоставление и
	 * сортировка перебираются за пару нажатий, а ручные шаблоны проверить нечем.
	 */
	public function allowsInlineCheck(): bool {
		return ! $this->needsManualReview() && ! match ( $this ) {
			self::Choice, self::Matching, self::Ordering, self::DragFill => true,
			default => false,
		};
	}

	/**
	 * Проверку выполняет только преподаватель: чекера в `TaskCheckerRegistry`
	 * нет, ответ уходит в pending, балл ставится вручную. Шире, чем
	 * {@see isFileAnswerShape()}: у «Задания Робо» ответ — код, а не файл.
	 */
	public function needsManualReview(): bool {
		return match ( $this ) {
			self::FileAnswer, self::AlternativeConditions, self::Robo => true,
			default => false,
		};
	}

	/**
	 * Материалы для ученика лежат вложениями медиатеки в поле `task_materials`
	 * («Материалы задания»), а не ссылками файловых полей File/FileCode.
	 */
	public function hasTaskMaterials(): bool {
		return match ( $this ) {
			self::FileAnswer, self::AlternativeConditions, self::Robo => true,
			default => false,
		};
	}

	/**
	 * Ответ ученика — только код, без строки ответа («Задание Робо»).
	 */
	public function isCodeOnlyAnswer(): bool {
		return self::Robo === $this;
	}

	/**
	 * Ответ ученика хранится JSON `{"text","code"}`. У Code/FileCode код —
	 * необязательное доп.поле рядом с обычным текстовым ответом: авто-проверка
	 * (`TextAnswerChecker`) идёт только по `task_answer`/`text`, код виден учителю
	 * информационно. У «Задания Робо» код — единственный ответ ({@see isCodeOnlyAnswer()}).
	 */
	public function hasCodeField(): bool {
		return match ( $this ) {
			self::Code, self::FileCode, self::Robo => true,
			default => false,
		};
	}
}
