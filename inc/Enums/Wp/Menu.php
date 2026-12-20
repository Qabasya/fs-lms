<?php

declare(strict_types=1);

namespace Inc\Enums\Wp;


enum Menu: string
{
	/** Слаги меню плагина.	 */
	case Main = 'fs_lms';

	case Subjects = 'fs_subjects';
	case Settings = 'fs_lms_settings';
	case BoilerplateManager = 'fs_boilerplate_manager';
	case LegacyTaskImport = 'fs_lms_legacy_task_import';
	case Groups = 'fs_lms_groups';
	case UserList = 'fs_lms_userlist';
	case Logs = 'fs_lms_logs';
	case PrintCenter = 'fs_lms_print_center';

	// ===== Обучение: единое меню банков контента =====
	case Learning         = 'fs_lms_learning';
	case LearningCourses  = 'fs_lms_learning_courses';
	case LearningLessons  = 'fs_lms_learning_lessons';
	case LearningWorks    = 'fs_lms_learning_works';
	case LearningAssessments = 'fs_lms_learning_assessments';
	case LearningTasks    = 'fs_lms_learning_tasks';
	case LearningArticles = 'fs_lms_learning_articles';
	case LearningProblems = 'fs_lms_learning_problems';

	case _Options = 'options.php';

	/** @return array<string,self> */
	public static function platformRoutes(): array {
		return array(
			'manage-home'     => self::Main,
			'manage-settings' => self::Settings,
			'manage-groups'   => self::Groups,
			'manage-users'    => self::UserList,
			'manage-logs'     => self::Logs,
			'manage-print'    => self::PrintCenter,
		);
	}

	public function page_title(): string {
		return match ( $this ) {
			self::Main      => 'Консоль',
			self::Subjects => 'Управление предметами',
			self::Settings        => 'Настройки',
			self::BoilerplateManager         => 'Управление типовыми условиями',
			self::LegacyTaskImport           => 'Перенос заданий (легаси)',
			self::Groups         => 'Управление группами',
			self::UserList         => 'Список пользователей',
			self::Logs         => 'Журналы',
			self::PrintCenter  => 'Центр печати',
			self::Learning         => 'Обучение',
			self::LearningCourses  => 'Курсы',
			self::LearningLessons  => 'Уроки',
			self::LearningWorks       => 'Работы',
			self::LearningAssessments => 'Экзамены',
			self::LearningTasks       => 'Задания предмета',
			self::LearningArticles    => 'Статьи предмета',
			self::LearningProblems    => 'Банк задач',
			self::_Options            => '',
		};
	}
	public function menu_title(): string {
		return match ( $this ) {
			self::Main               => 'Консоль',
			self::Subjects           => 'Предметы',
			self::Settings           => 'Настройки',
			self::BoilerplateManager => 'Boilerplate Manager',
			self::LegacyTaskImport   => 'Перенос заданий (легаси)',
			self::Groups             => 'Группы',
			self::UserList           => 'Пользователи',
			self::Logs               => 'Журналы',
			self::PrintCenter        => 'Центр печати',
			self::Learning           => 'Обучение',
			self::LearningCourses    => 'Курсы',
			self::LearningLessons    => 'Уроки',
			self::LearningWorks       => 'Работы',
			self::LearningAssessments => 'Экзамены',
			self::LearningTasks       => 'Задания предмета',
			self::LearningArticles    => 'Статьи предмета',
			self::LearningProblems    => 'Банк задач',
			self::_Options            => '',
		};
	}

	public function callback(): string {

		return match ( $this ) {
			self::Main               => 'adminDashboard',
			self::Subjects           => 'subjectsRoot',
			self::Settings           => 'settingsPage',
			self::BoilerplateManager => 'boilerplatePage',
			self::LegacyTaskImport   => 'legacyTaskImportPage',
			self::Groups             => 'groupsPage',
			self::UserList           => 'userlistPage',
			self::Logs               => 'logsPage',
			self::PrintCenter        => 'printCenterPage',
			self::Learning           => 'renderCourses',
			self::LearningCourses    => 'renderCourses',
			self::LearningLessons    => 'renderLessons',
			self::LearningWorks       => 'renderWorks',
			self::LearningAssessments => 'renderAssessments',
			self::LearningTasks       => 'renderTasks',
			self::LearningArticles    => 'renderArticles',
			self::_Options            => '',
		};
	}



}
