# Карта компонентов FS LMS — этап 1

Срез redesign, 40d7d491. Статический поиск по 1888 отслеживаемым файлам PHP, JS и SCSS в templates, inc, src/js и src/scss. Сгенерированные сборки и зависимости исключены. Номера указывают первое совпадение в файле. Это кандидаты на проверку, включая комментарии, данные и вызовы уже общих компонентов. Числа не измеряют количество дублей. Динамические имена классов и разметку WordPress сверять в браузере.

Для каждой строки при переносе фиксировать в задаче волны результат — общий компонент, адаптер, специализированный элемент с причиной, внешний виджет или ложное совпадение. Удалять только подтверждённые дубли. Правила и порядок — в [Tasks.md](../Tasks.md).

| Семейство | PHP | JS | SCSS |
|---|---:|---:|---:|
| Button | 118 | 66 | 30 |
| Field | 98 | 38 | 16 |
| Select | 51 | 34 | 1 |
| Checkbox / Toggle | 30 | 15 | 13 |
| Tooltip | 30 | 36 | 6 |
| Table | 47 | 14 | 5 |
| Pagination / Filters | 22 | 2 | 5 |
| Menu / Popover | 27 | 29 | 13 |
| Modal / Drawer | 65 | 106 | 38 |
| Toast / Alert | 34 | 58 | 15 |
| Badge | 42 | 26 | 31 |
| Card / Empty | 64 | 37 | 44 |
| Tabs / Navigation | 18 | 22 | 7 |
| Avatar / Color | 20 | 12 | 9 |
| Progress / Loading | 15 | 39 | 16 |
| Icons | 72 | 60 | 15 |
| Date / Time | 22 | 10 | 4 |
| Upload / Media | 6 | 8 | 1 |
| Copy / Secret | 4 | 16 | 8 |
| Search / Validation | 13 | 15 | 3 |
| Rich text / Math | 26 | 12 | 9 |
| Drag / Order | 23 | 14 | 5 |
| Timer / Countdown | 10 | 9 | 3 |
| Steps / Tiles | 4 | 8 | 10 |

## Button

Поиск: `<button|(?:fs|prof|cab)-btn|button-primary|button-secondary` без учёта регистра.

<details><summary>.php · 118</summary>

- `inc/MetaBoxes/Fields/AudioField.php:42`
- `inc/MetaBoxes/Fields/CriteriaField.php:48`
- `inc/MetaBoxes/Fields/DragFillField.php:53`
- `inc/MetaBoxes/Fields/FileAttachmentsField.php:44`
- `inc/MetaBoxes/Fields/LinkField.php:45`
- `inc/MetaBoxes/Fields/OptionsField.php:59`
- `inc/MetaBoxes/Fields/OrderItemsField.php:37`
- `inc/MetaBoxes/Fields/PairsField.php:41`
- `inc/Modules/AdSync/templates/application-modal-button.php:13`
- `inc/Modules/AdSync/templates/settings-section.php:82`
- `inc/Modules/DaData/templates/settings-section.php:61`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:86`
- `inc/Modules/VideoLibrary/templates/access-log.php:47`
- `inc/Modules/VideoLibrary/templates/settings-section.php:50`
- `templates/admin/boilerplates/boilerplate-editor.php:99`
- `templates/admin/components/UI/row_actions.php:17`
- `templates/admin/components/modals/alert-modal.php:11`
- `templates/admin/components/modals/bulk-pick-modal.php:24`
- `templates/admin/components/modals/bundle-export-modal.php:24`
- `templates/admin/components/modals/confirm-modal.php:6`
- `templates/admin/components/modals/draft-creator-modal.php:7`
- `templates/admin/components/modals/enrollment/academic-period-modal.php:7`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:47`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:18`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:20`
- `templates/admin/components/modals/enrollment/applications/application-view-modal.php:19`
- `templates/admin/components/modals/enrollment/applications/trial-access-modal.php:43`
- `templates/admin/components/modals/enrollment/archive-view-modal.php:18`
- `templates/admin/components/modals/enrollment/consent-definition-modal.php:9`
- `templates/admin/components/modals/enrollment/expel-modal.php:18`
- `templates/admin/components/modals/enrollment/group-modal.php:23`
- `templates/admin/components/modals/enrollment/group-students-modal.php:14`
- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:10`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:10`
- `templates/admin/components/modals/enrollment/restore-archive-modal.php:19`
- `templates/admin/components/modals/enrollment/room-modal.php:21`
- `templates/admin/components/modals/enrollment/select-parent-modal.php:18`
- `templates/admin/components/modals/enrollment/teacher-view-modal.php:18`
- `templates/admin/components/modals/help-modal.php:6`
- `templates/admin/components/modals/lecture-code-modal.php:21`
- `templates/admin/components/modals/lecture-image-modal.php:20`
- `templates/admin/components/modals/pii-export-modal.php:21`
- `templates/admin/components/modals/subject-modal.php:10`
- `templates/admin/components/modals/task-modal.php:9`
- `templates/admin/components/modals/taxonomy-modal.php:11`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:85`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:66`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:45`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:77`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:77`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:47`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:69`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:65`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:54`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:70`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:78`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:70`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:55`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:28`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:29`
- `templates/admin/components/tabs/settings-tabs/settings-4-email-templates.php:117`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:18`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:29`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:83`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:32`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:65`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-exclusions.php:19`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-subjects.php:32`
- `templates/admin/components/tabs/settings-tabs/settings-ranking.php:50`
- `templates/admin/components/tabs/subject-tabs/subject-2-tasks.php:28`
- `templates/admin/components/tabs/subject-tabs/subject-3-articles.php:29`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:123`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:41`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:99`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:59`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:145`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:115`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:96`
- `templates/admin/components/task-clone-button.php:21`
- `templates/admin/groups.php:26`
- `templates/admin/learning/bank-landing.php:22`
- `templates/admin/logs.php:74`
- `templates/admin/partials/legacy-import-form.php:68`
- `templates/admin/print-center.php:119`
- `templates/frontend/apply-fields.php:271`
- `templates/frontend/assessment/attempt-intro.php:54`
- `templates/frontend/assessment/attempt.php:78`
- `templates/frontend/assessment/ege-computer.php:101`
- `templates/frontend/assessment/hybrid-exam.php:37`
- `templates/frontend/assessment/kege/entry.php:55`
- `templates/frontend/assessment/kege/exam.php:69`
- `templates/frontend/assessment/kege/finish.php:96`
- `templates/frontend/assessment/partials/attempt-form-list.php:17`
- `templates/frontend/assessment/partials/attempt-question.php:107`
- `templates/frontend/auth-page.php:54`
- `templates/frontend/exam-entry.php:62`
- `templates/frontend/exam-order-status.php:25`
- `templates/frontend/exam-report.php:37`
- `templates/frontend/exam-result.php:81`
- `templates/frontend/exam-signup.php:153`
- `templates/frontend/join.php:579`
- `templates/frontend/lesson-player/partials/step-assessment.php:146`
- `templates/frontend/lesson-player/partials/step-broadcast.php:106`
- `templates/frontend/lesson-player/partials/step-work.php:117`
- `templates/frontend/lesson-player/partials/video-chrome.php:27`
- `templates/frontend/lesson-player/player.php:175`
- `templates/frontend/partials/all-tasks-body.php:52`
- `templates/frontend/partials/article-task-card.php:24`
- `templates/frontend/partials/articles-carousel.php:38`
- `templates/frontend/partials/exam-review.php:130`
- `templates/frontend/partials/filter-group.php:27`
- `templates/frontend/partials/filters-side.php:24`
- `templates/frontend/partials/report-error-button.php:15`
- `templates/frontend/partials/report-error-modal.php:21`
- `templates/frontend/profile.php:47`
- `templates/frontend/single-article.php:59`
- `templates/frontend/single-task.php:214`
- `templates/frontend/subject/articles.php:35`

</details>

<details><summary>.js · 66</summary>

- `inc/Modules/VideoLibrary/assets/admin.js:128`
- `src/js/admin/modals/confirm-modal.js:80`
- `src/js/admin/modals/enrollment/academic-period-modal.js:249`
- `src/js/admin/modals/enrollment/person/person-modal-base.js:241`
- `src/js/admin/modals/enrollment/select-parent-modal.js:215`
- `src/js/admin/modules/row-actions.js:11`
- `src/js/admin/modules/utils.js:239`
- `src/js/admin/services/course-access.js:17`
- `src/js/admin/services/course-builder.js:70`
- `src/js/admin/services/import-csv.js:304`
- `src/js/admin/services/settings/ranking-settings.js:75`
- `src/js/admin/services/slot-builder.js:160`
- `src/js/admin/services/step-editor.js:157`
- `src/js/admin/services/step-editors/inline-editor.js:186`
- `src/js/admin/services/step-editors/ref-editor.js:26`
- `src/js/admin/services/step-editors/video-editor.js:25`
- `src/js/admin/services/step-preview.js:98`
- `src/js/admin/services/task-editor.js:53`
- `src/js/assessment/exam-finish-dialog.js:20`
- `src/js/common/components/confirm-dialog.js:35`
- `src/js/common/components/copy-button.js:6`
- `src/js/frontend/components/task-card.js:22`
- `src/js/player/rail.js:69`
- `src/js/player/step-work.js:402`
- `src/js/profile/activity.js:212`
- `src/js/profile/app.js:467`
- `src/js/profile/course-tabs.js:97`
- `src/js/profile/dashboard.js:197`
- `src/js/profile/exams/exam-common.js:213`
- `src/js/profile/exams/exam-conduct.js:272`
- `src/js/profile/exams/exam-event-form.js:74`
- `src/js/profile/exams/exam-payments.js:62`
- `src/js/profile/exams/exam-plan.js:95`
- `src/js/profile/exams/exam-results.js:162`
- `src/js/profile/exams/exam-review.js:70`
- `src/js/profile/exams/exam-row-filters.js:27`
- `src/js/profile/exams/exam-scan.js:10`
- `src/js/profile/exams/exam-session-actions.js:36`
- `src/js/profile/exams/exam-session-form.js:84`
- `src/js/profile/exams/exam-sources.js:65`
- `src/js/profile/exams/learner-exams.js:198`
- `src/js/profile/groups.js:72`
- `src/js/profile/home-customization.js:7`
- `src/js/profile/indi-modal.js:76`
- `src/js/profile/journal.js:223`
- `src/js/profile/ktp.js:158`
- `src/js/profile/ktp/ktp-individual.js:56`
- `src/js/profile/ktp/ktp-offschedule-modal.js:44`
- `src/js/profile/ktp/ktp-popovers.js:47`
- `src/js/profile/ktp/ktp-templates.js:41`
- `src/js/profile/learner.js:168`
- `src/js/profile/menu-customization.js:26`
- `src/js/profile/new-tab.js:3`
- `src/js/profile/notifications.js:238`
- `src/js/profile/picker.js:18`
- `src/js/profile/program-window.js:79`
- `src/js/profile/ranking.js:81`
- `src/js/profile/schedule-view.js:26`
- `src/js/profile/segmented.js:17`
- `src/js/profile/substitutions.js:121`
- `src/js/profile/summary.js:202`
- `src/js/profile/task-render.js:58`
- `src/js/profile/teacher-courses.js:57`
- `src/js/profile/work-review-solution.js:10`
- `src/js/profile/work-review.js:161`
- `src/js/profile/works.js:251`

</details>

<details><summary>.scss · 30</summary>

- `src/scss/admin/_mixins.scss:377`
- `src/scss/admin/components/_buttons.scss:4`
- `src/scss/admin/components/_slot-builder.scss:164`
- `src/scss/admin/components/_utilities.scss:26`
- `src/scss/admin/components/modal/_base.scss:204`
- `src/scss/assessment/components/_attempt.scss:398`
- `src/scss/assessment/components/_hybrid.scss:106`
- `src/scss/common/components/_confirm-dialog.scss:40`
- `src/scss/frontend/_mixins.scss:165`
- `src/scss/frontend/_variables.scss:247`
- `src/scss/frontend/components/_answer.scss:8`
- `src/scss/frontend/components/_exam-result.scss:274`
- `src/scss/frontend/components/_exam-signup.scss:9`
- `src/scss/frontend/components/_report-error.scss:109`
- `src/scss/frontend/components/_sidebar.scss:38`
- `src/scss/frontend/components/_subject-page.scss:147`
- `src/scss/frontend/components/_tabs.scss:22`
- `src/scss/frontend/components/all-tasks/_states.scss:16`
- `src/scss/frontend/components/all-tasks/_task-card.scss:166`
- `src/scss/frontend/components/article/_task-card.scss:147`
- `src/scss/player/components/_shell.scss:346`
- `src/scss/player/components/_step-task.scss:529`
- `src/scss/profile/components/_buttons.scss:8`
- `src/scss/profile/components/_dashboard.scss:612`
- `src/scss/profile/components/_exams.scss:178`
- `src/scss/profile/components/_ktp.scss:77`
- `src/scss/profile/components/_overlays.scss:76`
- `src/scss/profile/components/_student-courses.scss:102`
- `src/scss/profile/components/_works.scss:118`
- `src/scss/shared/cabinet/_ui.scss:5`

</details>


## Field

Поиск: `<input|<textarea|fs-field|form-group|form-row` без учёта регистра.

<details><summary>.php · 98</summary>

- `inc/MetaBoxes/Fields/AssessmentKindField.php:22`
- `inc/MetaBoxes/Fields/AudioField.php:30`
- `inc/MetaBoxes/Fields/CheckboxField.php:21`
- `inc/MetaBoxes/Fields/CodeField.php:37`
- `inc/MetaBoxes/Fields/CriteriaField.php:62`
- `inc/MetaBoxes/Fields/DragFillField.php:40`
- `inc/MetaBoxes/Fields/FileAttachmentsField.php:38`
- `inc/MetaBoxes/Fields/GapTextField.php:41`
- `inc/MetaBoxes/Fields/InputField.php:37`
- `inc/MetaBoxes/Fields/LinkField.php:38`
- `inc/MetaBoxes/Fields/NumberInputField.php:18`
- `inc/MetaBoxes/Fields/OptionsField.php:39`
- `inc/MetaBoxes/Fields/OrderItemsField.php:50`
- `inc/MetaBoxes/Fields/PairsField.php:55`
- `inc/MetaBoxes/Fields/TextareaField.php:40`
- `inc/MetaBoxes/Fields/WorkTypeField.php:25`
- `inc/Modules/AdSync/templates/settings-section.php:46`
- `inc/Modules/ArticleBlocks/templates/encoded-field.php:5`
- `inc/Modules/DaData/templates/settings-section.php:38`
- `inc/Modules/PublicExams/Fields/ExamYearField.php:29`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:42`
- `inc/Modules/VideoLibrary/templates/access-log.php:37`
- `inc/Modules/VideoLibrary/templates/settings-section.php:56`
- `inc/Registrars/SubjectTaxonomyRegistrar.php:162`
- `templates/admin/boilerplates/boilerplate-editor.php:22`
- `templates/admin/components/UI/toggle.php:24`
- `templates/admin/components/modals/bulk-pick-modal.php:31`
- `templates/admin/components/modals/bundle-export-modal.php:31`
- `templates/admin/components/modals/draft-creator-modal.php:11`
- `templates/admin/components/modals/enrollment/academic-period-modal.php:15`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:54`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:23`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:25`
- `templates/admin/components/modals/enrollment/applications/application-view-modal.php:32`
- `templates/admin/components/modals/enrollment/applications/trial-access-modal.php:62`
- `templates/admin/components/modals/enrollment/archive-view-modal.php:31`
- `templates/admin/components/modals/enrollment/consent-definition-modal.php:17`
- `templates/admin/components/modals/enrollment/expel-modal.php:30`
- `templates/admin/components/modals/enrollment/group-modal.php:30`
- `templates/admin/components/modals/enrollment/group-students-modal.php:22`
- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:27`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:27`
- `templates/admin/components/modals/enrollment/restore-archive-modal.php:27`
- `templates/admin/components/modals/enrollment/room-modal.php:27`
- `templates/admin/components/modals/enrollment/select-parent-modal.php:22`
- `templates/admin/components/modals/enrollment/teacher-view-modal.php:22`
- `templates/admin/components/modals/lecture-code-modal.php:25`
- `templates/admin/components/modals/lecture-image-modal.php:24`
- `templates/admin/components/modals/pii-export-modal.php:35`
- `templates/admin/components/modals/subject-modal.php:16`
- `templates/admin/components/modals/task-modal.php:15`
- `templates/admin/components/modals/taxonomy-modal.php:17`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:43`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:37`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:38`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:49`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:57`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:38`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:42`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:42`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:36`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:38`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:42`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:35`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:53`
- `templates/admin/components/tabs/settings-tabs/settings-4-email-templates.php:91`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:80`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:47`
- `templates/admin/components/tabs/settings-tabs/settings-8-roles.php:70`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:11`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-exclusions.php:5`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-subjects.php:22`
- `templates/admin/components/tabs/settings-tabs/settings-ranking.php:18`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:45`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:104`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:64`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:150`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:121`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:72`
- `templates/admin/groups.php:43`
- `templates/admin/metaboxes/article-description.php:16`
- `templates/admin/partials/legacy-import-form.php:20`
- `templates/admin/print-center.php:53`
- `templates/admin/problems/source-input.php:14`
- `templates/frontend/apply-fields.php:5`
- `templates/frontend/assessment/hybrid-exam.php:36`
- `templates/frontend/assessment/kege/entry.php:47`
- `templates/frontend/assessment/partials/attempt-question.php:46`
- `templates/frontend/auth-page.php:40`
- `templates/frontend/exam-signup.php:14`
- `templates/frontend/join.php:5`
- `templates/frontend/lesson-player/partials/step-broadcast.php:147`
- `templates/frontend/lesson-player/partials/video-chrome.php:52`
- `templates/frontend/partials/all-tasks-body.php:58`
- `templates/frontend/partials/form-trap.php:20`
- `templates/frontend/partials/report-error-modal.php:17`
- `templates/frontend/subject/articles.php:41`

</details>

<details><summary>.js · 38</summary>

- `inc/Modules/ArticleBlocks/assets/editor-fields.js:4`
- `inc/Modules/VideoLibrary/assets/admin.js:132`
- `src/js/admin/modals/bulk-pick-modal.js:115`
- `src/js/admin/modals/enrollment/academic-period-modal.js:249`
- `src/js/admin/modules/picker.js:29`
- `src/js/admin/services/boilerplates.js:78`
- `src/js/admin/services/course-access.js:10`
- `src/js/admin/services/course-builder.js:69`
- `src/js/admin/services/required-tax-guard.js:246`
- `src/js/admin/services/settings/config-settings.js:38`
- `src/js/admin/services/step-editor.js:208`
- `src/js/admin/services/step-editors/inline-editor.js:87`
- `src/js/admin/services/step-editors/video-editor.js:23`
- `src/js/admin/services/tables/groups-table.js:141`
- `src/js/admin/services/task-editor.js:62`
- `src/js/common/validation-manager.js:4`
- `src/js/profile/app.js:433`
- `src/js/profile/exams/exam-conduct.js:501`
- `src/js/profile/exams/exam-event-form.js:53`
- `src/js/profile/exams/exam-payments.js:95`
- `src/js/profile/exams/exam-results.js:216`
- `src/js/profile/exams/exam-row-filters.js:35`
- `src/js/profile/exams/exam-scan.js:13`
- `src/js/profile/exams/exam-session-actions.js:33`
- `src/js/profile/exams/exam-session-form.js:73`
- `src/js/profile/exams/exam-sources.js:126`
- `src/js/profile/indi-modal.js:59`
- `src/js/profile/journal.js:257`
- `src/js/profile/ktp/ktp-calendar-model.js:118`
- `src/js/profile/ktp/ktp-individual.js:73`
- `src/js/profile/ktp/ktp-offschedule-modal.js:41`
- `src/js/profile/ktp/ktp-popovers.js:45`
- `src/js/profile/learner.js:268`
- `src/js/profile/student-search.js:16`
- `src/js/profile/substitutions.js:116`
- `src/js/profile/task-render.js:116`
- `src/js/profile/teacher-courses.js:55`
- `src/js/profile/work-review.js:156`

</details>

<details><summary>.scss · 16</summary>

- `src/scss/admin/components/_config.scss:16`
- `src/scss/admin/components/_email-templates.scss:29`
- `src/scss/admin/components/_field.scss:5`
- `src/scss/admin/components/_import.scss:11`
- `src/scss/admin/components/_task-fields.scss:20`
- `src/scss/admin/components/_work-settings.scss:12`
- `src/scss/admin/components/modal/_editable-field.scss:49`
- `src/scss/admin/components/modal/_forms.scss:8`
- `src/scss/admin/components/modal/_schedule-group.scss:23`
- `src/scss/common/components/_copy-button.scss:5`
- `src/scss/common/components/_validation.scss:3`
- `src/scss/frontend/_mixins.scss:64`
- `src/scss/frontend/components/_apply-form.scss:58`
- `src/scss/frontend/components/_auth-page.scss:62`
- `src/scss/frontend/components/_join-form.scss:55`
- `src/scss/player/components/_step-task.scss:216`

</details>


## Select

Поиск: `<select|render_fs_select|pickerbtnhtml|open(?:subject|group|student|option)?picker|combobox` без учёта регистра.

<details><summary>.php · 51</summary>

- `inc/MetaBoxes/Fields/AssessmentKindField.php:27`
- `inc/MetaBoxes/Fields/CriteriaField.php:34`
- `inc/MetaBoxes/Fields/WorkTypeField.php:30`
- `inc/Registrars/SubjectTaxonomyRegistrar.php:186`
- `templates/admin/components/UI/ui_renderers.php:137`
- `templates/admin/components/modals/bulk-pick-modal.php:30`
- `templates/admin/components/modals/draft-creator-modal.php:18`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:206`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:128`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:88`
- `templates/admin/components/modals/enrollment/applications/trial-access-modal.php:75`
- `templates/admin/components/modals/enrollment/expel-modal.php:34`
- `templates/admin/components/modals/enrollment/group-modal.php:37`
- `templates/admin/components/modals/enrollment/group-students-modal.php:31`
- `templates/admin/components/modals/lecture-code-modal.php:33`
- `templates/admin/components/modals/lecture-image-modal.php:37`
- `templates/admin/components/modals/task-modal.php:20`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:46`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:40`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:54`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:61`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:45`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:45`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:39`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:46`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:51`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:105`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:60`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-exclusions.php:8`
- `templates/admin/components/tabs/subject-tabs/subject-1-stats.php:128`
- `templates/admin/components/tabs/subject-tabs/subject-5-task-manager.php:39`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:33`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:90`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:53`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:140`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:110`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:75`
- `templates/admin/groups.php:45`
- `templates/admin/learning/bank-filters.php:16`
- `templates/admin/metaboxes/template-select.php:15`
- `templates/admin/partials/legacy-import-form.php:27`
- `templates/admin/print-center.php:57`
- `templates/admin/problems/problem-filters.php:20`
- `templates/admin/problems/subject-number-select.php:24`
- `templates/admin/subject/task-filters.php:19`
- `templates/frontend/apply-fields.php:44`
- `templates/frontend/join.php:156`
- `templates/frontend/lesson-player/partials/step-broadcast.php:122`
- `templates/frontend/lesson-player/partials/teacher-condition.php:66`
- `templates/frontend/lesson-player/partials/video-chrome.php:55`

</details>

<details><summary>.js · 34</summary>

- `inc/Modules/VideoLibrary/assets/admin.js:127`
- `src/js/admin/modules/picker.js:26`
- `src/js/admin/services/course-builder.js:4`
- `src/js/admin/services/ref-selector.js:164`
- `src/js/admin/services/required-tax-guard.js:244`
- `src/js/admin/services/slot-builder.js:4`
- `src/js/admin/services/step-editor.js:7`
- `src/js/admin/services/task-editor.js:68`
- `src/js/admin/services/template-manager.js:88`
- `src/js/profile/activity.js:20`
- `src/js/profile/dashboard.js:19`
- `src/js/profile/exams/exam-common.js:9`
- `src/js/profile/exams/exam-conduct.js:370`
- `src/js/profile/exams/exam-event-form.js:68`
- `src/js/profile/exams/exam-payments.js:91`
- `src/js/profile/exams/exam-results.js:174`
- `src/js/profile/exams/exam-row-filters.js:47`
- `src/js/profile/exams/exam-session-actions.js:68`
- `src/js/profile/exams/exam-session-form.js:76`
- `src/js/profile/exams/exam-sources.js:137`
- `src/js/profile/exams/exam-stats.js:106`
- `src/js/profile/indi-modal.js:60`
- `src/js/profile/journal.js:19`
- `src/js/profile/ktp.js:17`
- `src/js/profile/ktp/ktp-templates.js:191`
- `src/js/profile/learner-child.js:38`
- `src/js/profile/picker.js:4`
- `src/js/profile/ranking.js:3`
- `src/js/profile/student-search.js:17`
- `src/js/profile/substitutions.js:11`
- `src/js/profile/summary.js:19`
- `src/js/profile/task-render.js:264`
- `src/js/profile/work-review.js:277`
- `src/js/profile/works.js:21`

</details>

<details><summary>.scss · 1</summary>

- `src/scss/admin/_mixins.scss:113`

</details>


## Checkbox / Toggle

Поиск: `type=["'](checkbox|radio)|fs-toggle|render_fs_toggle|role="switch"` без учёта регистра.

<details><summary>.php · 30</summary>

- `inc/MetaBoxes/Fields/CheckboxField.php:10`
- `inc/MetaBoxes/Fields/GapTextField.php:49`
- `inc/MetaBoxes/Fields/OptionsField.php:42`
- `inc/Modules/AdSync/templates/settings-section.php:166`
- `inc/Registrars/SubjectTaxonomyRegistrar.php:166`
- `templates/admin/components/UI/toggle.php:5`
- `templates/admin/components/UI/ui_renderers.php:2`
- `templates/admin/components/modals/bundle-export-modal.php:31`
- `templates/admin/components/modals/enrollment/academic-period-modal.php:45`
- `templates/admin/components/modals/enrollment/group-modal.php:105`
- `templates/admin/components/modals/enrollment/restore-archive-modal.php:29`
- `templates/admin/components/modals/enrollment/room-modal.php:45`
- `templates/admin/components/modals/pii-export-modal.php:35`
- `templates/admin/components/modals/taxonomy-modal.php:34`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:84`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:54`
- `templates/admin/components/tabs/settings-tabs/settings-8-roles.php:71`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:203`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-subjects.php:16`
- `templates/admin/components/tabs/settings-tabs/settings-ranking.php:41`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:74`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:143`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:90`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:193`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:169`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:148`
- `templates/admin/dashboard.php:62`
- `templates/admin/partials/legacy-import-form.php:58`
- `templates/frontend/exam-signup.php:186`
- `templates/frontend/join.php:553`

</details>

<details><summary>.js · 15</summary>

- `src/js/admin/modals/bulk-pick-modal.js:115`
- `src/js/admin/services/course-access.js:10`
- `src/js/admin/services/module-toggle.js:14`
- `src/js/admin/services/required-tax-guard.js:245`
- `src/js/admin/services/tables/groups-table.js:141`
- `src/js/common/components/toggle.js:6`
- `src/js/frontend/services/exam-signup-tracking.js:32`
- `src/js/profile/exams/exam-conduct.js:501`
- `src/js/profile/exams/exam-event-form.js:70`
- `src/js/profile/exams/exam-results.js:267`
- `src/js/profile/exams/exam-session-form.js:80`
- `src/js/profile/exams/exam-sources.js:126`
- `src/js/profile/indi-modal.js:150`
- `src/js/profile/journal.js:257`
- `src/js/profile/task-render.js:218`

</details>

<details><summary>.scss · 13</summary>

- `src/scss/admin/components/_course-builder.scss:332`
- `src/scss/admin/components/_tables.scss:33`
- `src/scss/admin/components/_task-fields.scss:65`
- `src/scss/admin/components/modal/_editable-field.scss:70`
- `src/scss/admin/components/modal/_schedule-group.scss:74`
- `src/scss/admin/components/modal/_utilities.scss:56`
- `src/scss/common/components/_toggle.scss:3`
- `src/scss/frontend/_mixins.scss:114`
- `src/scss/frontend/components/_apply-form.scss:87`
- `src/scss/frontend/components/_auth-page.scss:76`
- `src/scss/frontend/components/_join-form.scss:94`
- `src/scss/profile/components/_exams.scss:146`
- `src/scss/profile/components/_overlays.scss:93`

</details>


## Tooltip

Поиск: `data-tooltip|fs-tip|tooltip|worksTip|title=["']` без учёта регистра.

<details><summary>.php · 30</summary>

- `inc/MetaBoxes/Fields/BaseField.php:42`
- `inc/MetaBoxes/Fields/CriteriaField.php:31`
- `inc/MetaBoxes/Fields/FileAttachmentsField.php:35`
- `inc/Services/Course/ContentUsageService.php:205`
- `templates/admin/boilerplates/boilerplate-list.php:70`
- `templates/admin/components/content-usage-badge.php:6`
- `templates/admin/components/modals/enrollment/consent-definition-modal.php:30`
- `templates/admin/components/modals/enrollment/group-modal.php:72`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:103`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:91`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:115`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:32`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:129`
- `templates/admin/components/tabs/settings-tabs/settings-4-email-templates.php:86`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:80`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:200`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:55`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:227`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:120`
- `templates/admin/components/task-clone-button.php:26`
- `templates/frontend/assessment/attempt-shell-header.php:41`
- `templates/frontend/exam-signup.php:139`
- `templates/frontend/lesson-player/partials/rail.php:23`
- `templates/frontend/lesson-player/partials/step-assessment.php:120`
- `templates/frontend/lesson-player/partials/step-work.php:100`
- `templates/frontend/lesson-player/partials/teacher-work.php:32`
- `templates/frontend/lesson-player/partials/video-chrome.php:40`
- `templates/frontend/lesson-player/player.php:147`
- `templates/frontend/partials/exam-review.php:56`
- `templates/frontend/profile.php:47`

</details>

<details><summary>.js · 36</summary>

- `src/js/admin/modals/alert-modal.js:38`
- `src/js/admin/modals/confirm-modal.js:50`
- `src/js/admin/services/course-builder.js:140`
- `src/js/admin/services/step-editor.js:157`
- `src/js/admin/services/step-editors/inline-editor.js:107`
- `src/js/admin/services/step-editors/lecture-blocks.js:37`
- `src/js/admin/services/step-editors/ref-editor.js:36`
- `src/js/admin/services/step-editors/video-editor.js:24`
- `src/js/common/common.js:5`
- `src/js/common/components/tooltip.js:4`
- `src/js/profile/activity.js:263`
- `src/js/profile/app.js:467`
- `src/js/profile/dashboard.js:197`
- `src/js/profile/exams/exam-conduct.js:422`
- `src/js/profile/exams/exam-plan.js:115`
- `src/js/profile/exams/exam-results.js:202`
- `src/js/profile/exams/exam-review.js:70`
- `src/js/profile/exams/exam-session-form.js:75`
- `src/js/profile/exams/exam-sources.js:65`
- `src/js/profile/exams/exam-stats.js:139`
- `src/js/profile/groups.js:99`
- `src/js/profile/home-customization.js:70`
- `src/js/profile/journal.js:183`
- `src/js/profile/ktp.js:158`
- `src/js/profile/ktp/ktp-individual.js:82`
- `src/js/profile/ktp/ktp-popovers.js:44`
- `src/js/profile/ktp/ktp-templates.js:18`
- `src/js/profile/learner.js:168`
- `src/js/profile/menu-customization.js:26`
- `src/js/profile/ranking.js:36`
- `src/js/profile/summary.js:342`
- `src/js/profile/task-render.js:42`
- `src/js/profile/work-card.js:60`
- `src/js/profile/work-review.js:181`
- `src/js/profile/works.js:318`
- `src/js/tinymce/editor-blocks.js:268`

</details>

<details><summary>.scss · 6</summary>

- `src/scss/admin/components/_config.scss:351`
- `src/scss/admin/components/_print-center.scss:69`
- `src/scss/admin/components/_tables.scss:262`
- `src/scss/common/common.scss:8`
- `src/scss/common/components/_tooltip.scss:11`
- `src/scss/shared/_tokens.scss:120`

</details>


## Table

Поиск: `<table|fs-table|wp_list_table|wp-list-table|jgrid` без учёта регистра.

<details><summary>.php · 47</summary>

- `inc/Cli/ExamCommand.php:122`
- `inc/Modules/AdSync/templates/settings-section.php:132`
- `inc/Modules/ArticleBlocks/Services/ArticleBlockRenderer.php:18`
- `inc/Modules/VideoLibrary/templates/access-log.php:56`
- `templates/admin/boilerplates/boilerplate-list.php:22`
- `templates/admin/components/ajax-tables/articles-ajax-table.php:7`
- `templates/admin/components/ajax-tables/task-ajax-table.php:8`
- `templates/admin/components/ajax-tables/tasks-ajax-table.php:7`
- `templates/admin/components/modals/enrollment/select-parent-modal.php:37`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:105`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:54`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:89`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:67`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:85`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:81`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:70`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:103`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:86`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:50`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:66`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:27`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:32`
- `templates/admin/components/tabs/settings-tabs/settings-8-roles.php:44`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:30`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:186`
- `templates/admin/components/tabs/settings-tabs/settings-home-layout.php:28`
- `templates/admin/components/tabs/subject-tabs/subject-1-stats.php:22`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:25`
- `templates/admin/components/tabs/subject-tabs/subject-5-task-manager.php:18`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:58`
- `templates/admin/components/tabs/userlist-tabs/userlist-1-applications.php:190`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:139`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:85`
- `templates/admin/components/tabs/userlist-tabs/userlist-4-teachers.php:64`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:189`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:165`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:108`
- `templates/admin/groups.php:106`
- `templates/admin/partials/legacy-import-form.php:15`
- `templates/admin/print-center.php:143`
- `templates/emails/bodies/otp_code.php:17`
- `templates/emails/bodies/welcome_with_credentials.php:17`
- `templates/frontend/assessment/kege/finish.php:141`
- `templates/frontend/exam-report.php:68`

</details>

<details><summary>.js · 14</summary>

- `src/js/admin/admin.js:87`
- `src/js/admin/managers/subject-modal-manager.js:497`
- `src/js/admin/modules/utils.js:203`
- `src/js/admin/services/import-csv.js:306`
- `src/js/admin/services/step-editors/inline-editor.js:132`
- `src/js/admin/services/tables/groups-table.js:314`
- `src/js/admin/services/task-bulk-edit.js:186`
- `src/js/profile/exams/exam-common.js:245`
- `src/js/profile/exams/exam-results.js:258`
- `src/js/profile/exams/exam-stats.js:165`
- `src/js/profile/journal.js:178`
- `src/js/profile/ranking.js:65`
- `src/js/profile/task-render.js:214`
- `src/js/tinymce/editor-blocks.js:15`

</details>

<details><summary>.scss · 5</summary>

- `src/scss/admin/components/_logs.scss:70`
- `src/scss/admin/components/_tables.scss:8`
- `src/scss/profile/components/_journal.scss:40`
- `src/scss/profile/components/_ranking.scss:5`
- `src/scss/shared/_content-tables.scss:40`

</details>


## Pagination / Filters

Поиск: `paginate_links|pagination|filter-bar|logs-filters|tablenav-pages` без учёта регистра.

<details><summary>.php · 22</summary>

- `inc/Modules/VideoLibrary/templates/access-log.php:36`
- `templates/admin/components/UI/ui_renderers.php:170`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:42`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:36`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:37`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:48`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:56`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:37`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:35`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:37`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:40`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:41`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:103`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:63`
- `templates/admin/components/tabs/userlist-tabs/userlist-4-teachers.php:176`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:149`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:120`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:71`
- `templates/admin/groups.php:42`
- `templates/frontend/partials/all-tasks-body.php:215`

</details>

<details><summary>.js · 2</summary>

- `src/js/admin/services/tables/posts-table.js:102`
- `src/js/frontend/services/all-tasks-page.js:60`

</details>

<details><summary>.scss · 5</summary>

- `src/scss/admin/admin.scss:10`
- `src/scss/admin/components/_filter-bar.scss:9`
- `src/scss/admin/components/_logs.scss:7`
- `src/scss/frontend/components/_auth-page.scss:168`
- `src/scss/frontend/components/all-tasks/_states.scss:37`

</details>


## Menu / Popover

Поиск: `popover|row.actions|ctx.menu|dropdown|aria-haspopup` без учёта регистра.

<details><summary>.php · 27</summary>

- `inc/Controllers/Course/BankRowActionsController.php:32`
- `inc/Controllers/Course/LearningMenuController.php:25`
- `inc/Controllers/Subject/ContentDeletionGuard.php:45`
- `inc/Modules/AdSync/templates/settings-section.php:157`
- `inc/Modules/ArticleBlocks/Builders/ElementMapBuilder.php:74`
- `templates/admin/boilerplates/boilerplate-list.php:12`
- `templates/admin/components/UI/row_actions.php:6`
- `templates/admin/components/ajax-tables/articles-ajax-table.php:22`
- `templates/admin/components/ajax-tables/task-ajax-table.php:6`
- `templates/admin/components/ajax-tables/tasks-ajax-table.php:25`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:11`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:64`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:12`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:9`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:15`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:59`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:14`
- `templates/admin/components/tabs/subject-tabs/subject-5-task-manager.php:10`
- `templates/admin/components/tabs/userlist-tabs/userlist-1-applications.php:162`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:21`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:17`
- `templates/admin/components/tabs/userlist-tabs/userlist-4-teachers.php:17`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:16`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:18`
- `templates/admin/course-builder.php:23`
- `templates/admin/groups.php:17`
- `templates/frontend/profile.php:79`

</details>

<details><summary>.js · 29</summary>

- `inc/Modules/AdSync/assets/admin.js:34`
- `src/js/admin/admin.js:12`
- `src/js/admin/managers/enrollment/applications/application-enrollment-modal-manager.js:7`
- `src/js/admin/managers/enrollment/room-modal-manager.js:1`
- `src/js/admin/managers/enrollment/student-transfer-manager.js:33`
- `src/js/admin/managers/task-modal-manager.js:70`
- `src/js/admin/modals/enrollment/applications/application-enrollment-modal.js:7`
- `src/js/admin/modals/enrollment/group-modal.js:43`
- `src/js/admin/modals/task-modal.js:115`
- `src/js/admin/modules/picker.js:28`
- `src/js/admin/modules/row-actions.js:5`
- `src/js/admin/services/problem-bank-fields.js:49`
- `src/js/admin/services/ref-selector.js:37`
- `src/js/admin/services/settings/avatar-settings.js:68`
- `src/js/admin/services/settings/config-settings.js:22`
- `src/js/admin/services/step-editor.js:170`
- `src/js/admin/services/task-bulk-edit.js:1`
- `src/js/admin/services/template-manager.js:9`
- `src/js/frontend/components/task-widget.js:448`
- `src/js/profile/app.js:510`
- `src/js/profile/exams/exam-conduct.js:641`
- `src/js/profile/exams/exam-sources.js:209`
- `src/js/profile/indi-modal.js:141`
- `src/js/profile/journal.js:418`
- `src/js/profile/ktp.js:9`
- `src/js/profile/ktp/ktp-popovers.js:18`
- `src/js/profile/notifications.js:6`
- `src/js/profile/task-render.js:111`
- `src/js/profile/utils.js:178`

</details>

<details><summary>.scss · 13</summary>

- `src/scss/admin/_mixins.scss:250`
- `src/scss/admin/_variables.scss:57`
- `src/scss/admin/components/_config.scss:200`
- `src/scss/admin/components/_consents.scss:35`
- `src/scss/admin/components/_course-builder.scss:3`
- `src/scss/admin/components/_picker-popover.scss:1`
- `src/scss/admin/components/_ref-selector.scss:85`
- `src/scss/admin/components/_subject-tabs.scss:2`
- `src/scss/admin/components/_tables.scss:79`
- `src/scss/frontend/components/_join-form.scss:127`
- `src/scss/profile/components/_notifications.scss:3`
- `src/scss/profile/components/_overlays.scss:16`
- `src/scss/profile/components/_summary.scss:405`

</details>


## Modal / Drawer

Поиск: `<dialog|modal|confirmDialog|gradePop|role="dialog"|drawer` без учёта регистра.

<details><summary>.php · 65</summary>

- `inc/Callbacks/Enrollment/ParentLinkCallbacks.php:21`
- `inc/Callbacks/Subject/SubjectValidationCallbacks.php:373`
- `inc/Controllers/Course/BankRowActionsController.php:37`
- `inc/Controllers/Enrollment/ExpulsionController.php:58`
- `inc/Controllers/System/AdminFooterModalsController.php:14`
- `inc/Controllers/Task/TaskCreationController.php:87`
- `inc/Core/Assets/AdminLocalizations.php:45`
- `inc/Core/Enqueue.php:31`
- `inc/Init.php:21`
- `inc/Modules/AdSync/Controllers/AdAccountController.php:18`
- `inc/Modules/AdSync/templates/application-modal-button.php:3`
- `inc/Modules/DaData/templates/settings-section.php:27`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:29`
- `templates/admin/boilerplates/boilerplate-editor.php:116`
- `templates/admin/boilerplates/boilerplate-list.php:90`
- `templates/admin/components/modals/alert-modal.php:1`
- `templates/admin/components/modals/bulk-pick-modal.php:8`
- `templates/admin/components/modals/bundle-export-modal.php:19`
- `templates/admin/components/modals/confirm-modal.php:1`
- `templates/admin/components/modals/draft-creator-modal.php:1`
- `templates/admin/components/modals/enrollment/academic-period-modal.php:1`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:37`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:12`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:14`
- `templates/admin/components/modals/enrollment/applications/application-view-modal.php:13`
- `templates/admin/components/modals/enrollment/applications/trial-access-modal.php:33`
- `templates/admin/components/modals/enrollment/archive-view-modal.php:12`
- `templates/admin/components/modals/enrollment/consent-definition-modal.php:3`
- `templates/admin/components/modals/enrollment/expel-modal.php:4`
- `templates/admin/components/modals/enrollment/group-modal.php:17`
- `templates/admin/components/modals/enrollment/group-students-modal.php:8`
- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:16`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:16`
- `templates/admin/components/modals/enrollment/restore-archive-modal.php:11`
- `templates/admin/components/modals/enrollment/room-modal.php:15`
- `templates/admin/components/modals/enrollment/select-parent-modal.php:12`
- `templates/admin/components/modals/enrollment/teacher-view-modal.php:12`
- `templates/admin/components/modals/help-modal.php:1`
- `templates/admin/components/modals/lecture-code-modal.php:5`
- `templates/admin/components/modals/lecture-image-modal.php:5`
- `templates/admin/components/modals/pii-export-modal.php:16`
- `templates/admin/components/modals/subject-modal.php:2`
- `templates/admin/components/modals/task-modal.php:1`
- `templates/admin/components/modals/taxonomy-modal.php:4`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:98`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:235`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:18`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:189`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:76`
- `templates/admin/components/tabs/userlist-tabs/userlist-1-applications.php:532`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:362`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:136`
- `templates/admin/components/tabs/userlist-tabs/userlist-4-teachers.php:180`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:413`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:183`
- `templates/admin/groups.php:26`
- `templates/admin/settings.php:109`
- `templates/admin/subject.php:92`
- `templates/frontend/assessment/ege-computer.php:119`
- `templates/frontend/lesson-player/player.php:275`
- `templates/frontend/partials/report-error-button.php:3`
- `templates/frontend/partials/report-error-modal.php:13`
- `templates/frontend/profile.php:96`
- `templates/frontend/single-article.php:166`
- `templates/frontend/single-task.php:298`

</details>

<details><summary>.js · 106</summary>

- `inc/Modules/AdSync/assets/applications.js:20`
- `src/js/admin/_types.js:197`
- `src/js/admin/admin.js:36`
- `src/js/admin/managers/enrollment-api.js:5`
- `src/js/admin/managers/enrollment/academic-period-modal-manager.js:2`
- `src/js/admin/managers/enrollment/applications/application-enrollment-modal-manager.js:2`
- `src/js/admin/managers/enrollment/applications/application-modal-manager-base.js:2`
- `src/js/admin/managers/enrollment/applications/application-modal-manager.js:2`
- `src/js/admin/managers/enrollment/applications/application-review-modal-manager.js:2`
- `src/js/admin/managers/enrollment/applications/trial-access-modal-manager.js:1`
- `src/js/admin/managers/enrollment/archive-view-modal-manager.js:2`
- `src/js/admin/managers/enrollment/expel-modal-manager.js:2`
- `src/js/admin/managers/enrollment/group-modal-manager.js:2`
- `src/js/admin/managers/enrollment/person/parent-person-modal-manager.js:2`
- `src/js/admin/managers/enrollment/person/person-modal-actions.js:2`
- `src/js/admin/managers/enrollment/person/student-person-modal-manager.js:2`
- `src/js/admin/managers/enrollment/person/teacher-view-modal-manager.js:2`
- `src/js/admin/managers/enrollment/room-modal-manager.js:3`
- `src/js/admin/managers/enrollment/student-transfer-manager.js:1`
- `src/js/admin/managers/help-modal-manager.js:2`
- `src/js/admin/managers/subject-modal-manager.js:2`
- `src/js/admin/managers/task-modal-manager.js:2`
- `src/js/admin/managers/taxonomy-modal-manager.js:2`
- `src/js/admin/modals/alert-modal.js:2`
- `src/js/admin/modals/bulk-pick-modal.js:2`
- `src/js/admin/modals/bundle-export-modal.js:2`
- `src/js/admin/modals/confirm-modal.js:2`
- `src/js/admin/modals/draft-creator-modal.js:3`
- `src/js/admin/modals/enrollment/academic-period-modal.js:2`
- `src/js/admin/modals/enrollment/applications/application-enrollment-modal.js:2`
- `src/js/admin/modals/enrollment/applications/application-modal-base.js:2`
- `src/js/admin/modals/enrollment/applications/application-modal.js:2`
- `src/js/admin/modals/enrollment/applications/application-review-modal.js:2`
- `src/js/admin/modals/enrollment/applications/application-view-modal.js:2`
- `src/js/admin/modals/enrollment/applications/trial-access-modal.js:2`
- `src/js/admin/modals/enrollment/archive-view-modal.js:2`
- `src/js/admin/modals/enrollment/expel-modal.js:2`
- `src/js/admin/modals/enrollment/group-modal.js:2`
- `src/js/admin/modals/enrollment/person/parent-person-modal.js:2`
- `src/js/admin/modals/enrollment/person/person-modal-base.js:2`
- `src/js/admin/modals/enrollment/person/student-person-modal.js:2`
- `src/js/admin/modals/enrollment/restore-archive-modal.js:2`
- `src/js/admin/modals/enrollment/room-modal.js:2`
- `src/js/admin/modals/enrollment/select-parent-modal.js:4`
- `src/js/admin/modals/enrollment/teacher-view-modal.js:2`
- `src/js/admin/modals/help-modal.js:2`
- `src/js/admin/modals/lecture-code-modal.js:2`
- `src/js/admin/modals/lecture-image-modal.js:2`
- `src/js/admin/modals/pii-export-modal.js:2`
- `src/js/admin/modals/report-text-modal.js:2`
- `src/js/admin/modals/subject-modal.js:2`
- `src/js/admin/modals/task-modal.js:2`
- `src/js/admin/modals/taxonomy-modal.js:2`
- `src/js/admin/modules/modal-base.js:2`
- `src/js/admin/modules/row-actions.js:61`
- `src/js/admin/modules/ui.js:4`
- `src/js/admin/modules/utils.js:100`
- `src/js/admin/services/boilerplates.js:13`
- `src/js/admin/services/content-clone.js:18`
- `src/js/admin/services/course-builder.js:10`
- `src/js/admin/services/exam-guest-link.js:8`
- `src/js/admin/services/hard-delete-student-service.js:7`
- `src/js/admin/services/log-archive.js:10`
- `src/js/admin/services/pii-export-service.js:13`
- `src/js/admin/services/ref-selector.js:2`
- `src/js/admin/services/settings/avatar-settings.js:2`
- `src/js/admin/services/settings/config-settings.js:2`
- `src/js/admin/services/settings/consent-settings.js:8`
- `src/js/admin/services/slot-builder.js:8`
- `src/js/admin/services/step-editor.js:6`
- `src/js/admin/services/step-editors/lecture-blocks.js:1`
- `src/js/admin/services/step-preview.js:94`
- `src/js/admin/services/subject-transfer-service.js:18`
- `src/js/admin/services/tables/applications-table.js:15`
- `src/js/admin/services/tables/archive-table.js:1`
- `src/js/admin/services/tables/groups-table.js:9`
- `src/js/admin/services/tables/leads-table.js:1`
- `src/js/admin/services/tables/logs-table.js:17`
- `src/js/admin/services/tables/students-table.js:12`
- `src/js/admin/services/task-bulk-edit.js:12`
- `src/js/admin/services/task-editor.js:11`
- `src/js/assessment/exam-finish-dialog.js:10`
- `src/js/common/components/confirm-dialog.js:11`
- `src/js/frontend/components/report-error.js:6`
- `src/js/kege/kege-exam.js:13`
- `src/js/player/step-work.js:391`
- `src/js/profile/app.js:5`
- `src/js/profile/exams/exam-conduct.js:11`
- `src/js/profile/exams/exam-event-form.js:12`
- `src/js/profile/exams/exam-plan.js:14`
- `src/js/profile/exams/exam-results.js:20`
- `src/js/profile/exams/exam-session-actions.js:12`
- `src/js/profile/exams/exam-session-form.js:3`
- `src/js/profile/exams/exam-sources.js:13`
- `src/js/profile/exams/learner-exams.js:15`
- `src/js/profile/groups.js:13`
- `src/js/profile/indi-modal.js:19`
- `src/js/profile/journal.js:13`
- `src/js/profile/ktp.js:14`
- `src/js/profile/ktp/ktp-individual.js:16`
- `src/js/profile/ktp/ktp-offschedule-modal.js:5`
- `src/js/profile/ranking.js:2`
- `src/js/profile/summary.js:17`
- `src/js/profile/utils.js:247`
- `src/js/profile/work-review.js:3`
- `src/js/profile/works.js:23`

</details>

<details><summary>.scss · 38</summary>

- `src/scss/admin/_mixins.scss:247`
- `src/scss/admin/_variables.scss:70`
- `src/scss/admin/admin.scss:14`
- `src/scss/admin/components/_bundle.scss:6`
- `src/scss/admin/components/_card.scss:10`
- `src/scss/admin/components/_config.scss:173`
- `src/scss/admin/components/_course-builder.scss:23`
- `src/scss/admin/components/_import.scss:26`
- `src/scss/admin/components/_lecture-blocks.scss:5`
- `src/scss/admin/components/_modal.scss:2`
- `src/scss/admin/components/_modules-dashboard.scss:26`
- `src/scss/admin/components/_picker-popover.scss:11`
- `src/scss/admin/components/_pii-export.scss:6`
- `src/scss/admin/components/_print-center.scss:73`
- `src/scss/admin/components/_ref-selector.scss:91`
- `src/scss/admin/components/_step-editor.scss:26`
- `src/scss/admin/components/_tables.scss:179`
- `src/scss/admin/components/_task-editor.scss:19`
- `src/scss/admin/components/modal/_accordion.scss:6`
- `src/scss/admin/components/modal/_alert.scss:5`
- `src/scss/admin/components/modal/_base.scss:11`
- `src/scss/admin/components/modal/_expel.scss:5`
- `src/scss/admin/components/modal/_mixins.scss:12`
- `src/scss/admin/components/modal/_person-field.scss:76`
- `src/scss/admin/components/modal/_redirect-box.scss:7`
- `src/scss/admin/components/modal/_schedule-group.scss:5`
- `src/scss/admin/components/modal/_utilities.scss:5`
- `src/scss/common/components/_confirm-dialog.scss:8`
- `src/scss/common/components/_toggle.scss:27`
- `src/scss/frontend/components/_report-error.scss:40`
- `src/scss/kege/kege.scss:11`
- `src/scss/player/_variables.scss:32`
- `src/scss/player/components/_shell.scss:259`
- `src/scss/player/components/_step-work.scss:4`
- `src/scss/profile/components/_exams.scss:158`
- `src/scss/profile/components/_overlays.scss:97`
- `src/scss/profile/components/_work-review.scss:3`
- `src/scss/shared/_tokens.scss:113`

</details>


## Toast / Alert

Поиск: `toast|role="alert"|prof-pin|admin.notice|notice-error` без учёта регистра.

<details><summary>.php · 34</summary>

- `inc/Callbacks/Subject/SubjectPageCallbacks.php:164`
- `inc/Callbacks/Subject/SubjectValidationCallbacks.php:39`
- `inc/Contracts/CaptchaProviderInterface.php:42`
- `inc/Controllers/Assessment/AssessmentMetaBoxController.php:84`
- `inc/Controllers/Course/BankChromeController.php:41`
- `inc/Controllers/Course/SelfPacedContentGuardController.php:36`
- `inc/Controllers/Course/WorkMetaBoxController.php:62`
- `inc/Controllers/Exam/ExamVariantGuardController.php:59`
- `inc/Controllers/Pages/BoilerplatePageController.php:58`
- `inc/Controllers/Problems/ProblemsController.php:74`
- `inc/Controllers/Subject/ContentDeletionGuard.php:48`
- `inc/Controllers/Subject/SubjectController.php:132`
- `inc/Controllers/System/AdminController.php:284`
- `inc/Controllers/Task/MetaBoxController.php:95`
- `inc/Core/Activate.php:120`
- `inc/DTO/Assessment/EgeCompletenessResult.php:43`
- `inc/Modules/VideoLibrary/Controllers/VideoLibrarySettingsController.php:54`
- `inc/Services/Captcha/CaptchaService.php:36`
- `inc/Services/CaptchaProviders/NullCaptchaProvider.php:19`
- `inc/Services/Task/TaskPublishGuard.php:12`
- `templates/admin/components/bank-notice.php:11`
- `templates/admin/components/content-delete-blocked-notice.php:3`
- `templates/admin/components/exam-variant-frozen-notice.php:3`
- `templates/admin/components/problems-bank-notice.php:8`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:387`
- `templates/admin/settings.php:101`
- `templates/admin/subject.php:83`
- `templates/admin/userlist.php:78`
- `templates/frontend/assessment/attempt-shell-footer.php:22`
- `templates/frontend/assessment/ege-computer.php:118`
- `templates/frontend/auth-page.php:31`
- `templates/frontend/exam-signup.php:121`
- `templates/frontend/lesson-player/player.php:175`
- `templates/frontend/profile.php:100`

</details>

<details><summary>.js · 58</summary>

- `src/js/admin/admin.js:30`
- `src/js/admin/managers/enrollment/student-transfer-manager.js:12`
- `src/js/admin/modules/toast.js:1`
- `src/js/admin/modules/utils.js:7`
- `src/js/admin/services/assessment-builder.js:4`
- `src/js/admin/services/course-builder.js:9`
- `src/js/admin/services/course-persistence.js:3`
- `src/js/admin/services/hard-delete-student-service.js:151`
- `src/js/admin/services/print-center.js:11`
- `src/js/admin/services/recent-posts.js:166`
- `src/js/admin/services/required-tax-guard.js:214`
- `src/js/admin/services/roles-settings.js:2`
- `src/js/admin/services/settings/email-template-settings.js:223`
- `src/js/admin/services/slot-builder.js:7`
- `src/js/admin/services/step-editor.js:5`
- `src/js/admin/services/step-editors/ref-editor.js:3`
- `src/js/admin/services/tables/posts-table.js:330`
- `src/js/admin/services/task-editor.js:16`
- `src/js/admin/services/task-template-type.js:2`
- `src/js/admin/services/template-manager.js:26`
- `src/js/common/components/toast.js:6`
- `src/js/common/icons.js:19`
- `src/js/frontend/services/assessment.js:10`
- `src/js/kege/kege-entry.js:18`
- `src/js/kege/kege-exam.js:16`
- `src/js/player/core.js:12`
- `src/js/player/rail.js:15`
- `src/js/player/shell.js:2`
- `src/js/player/step-broadcast.js:9`
- `src/js/player/step-work.js:30`
- `src/js/profile/app.js:5`
- `src/js/profile/exams/exam-common.js:7`
- `src/js/profile/exams/exam-conduct.js:11`
- `src/js/profile/exams/exam-event-form.js:12`
- `src/js/profile/exams/exam-payments.js:8`
- `src/js/profile/exams/exam-plan.js:12`
- `src/js/profile/exams/exam-results.js:10`
- `src/js/profile/exams/exam-scan.js:1`
- `src/js/profile/exams/exam-session-actions.js:12`
- `src/js/profile/exams/exam-session-form.js:14`
- `src/js/profile/exams/exam-sources.js:13`
- `src/js/profile/exams/learner-exams.js:184`
- `src/js/profile/groups.js:10`
- `src/js/profile/home-layout-preferences.js:4`
- `src/js/profile/indi-modal.js:27`
- `src/js/profile/journal.js:13`
- `src/js/profile/ktp.js:12`
- `src/js/profile/ktp/ktp-individual.js:13`
- `src/js/profile/ktp/ktp-offschedule-modal.js:13`
- `src/js/profile/ktp/ktp-popovers.js:7`
- `src/js/profile/learner.js:10`
- `src/js/profile/new-tab.js:8`
- `src/js/profile/notifications.js:14`
- `src/js/profile/substitutions.js:8`
- `src/js/profile/summary.js:13`
- `src/js/profile/utils.js:10`
- `src/js/profile/work-review.js:10`
- `src/js/profile/works.js:18`

</details>

<details><summary>.scss · 15</summary>

- `src/scss/admin/components/_course-builder.scss:17`
- `src/scss/admin/components/_learning-bank.scss:3`
- `src/scss/assessment/components/_hybrid.scss:110`
- `src/scss/common/common.scss:7`
- `src/scss/common/components/_toast.scss:4`
- `src/scss/kege/_variables.scss:30`
- `src/scss/kege/components/_base.scss:125`
- `src/scss/player/_variables.scss:33`
- `src/scss/player/components/_shell.scss:355`
- `src/scss/profile/_variables.scss:41`
- `src/scss/profile/components/_notifications.scss:113`
- `src/scss/profile/components/_overlays.scss:8`
- `src/scss/shared/_tokens.scss:112`
- `src/scss/shared/cabinet/_theme.scss:87`
- `src/scss/shared/cabinet/_ui.scss:191`

</details>


## Badge

Поиск: `badge|state-pill|status-pill` без учёта регистра.

<details><summary>.php · 42</summary>

- `inc/Callbacks/Profile/NotificationCallbacks.php:37`
- `inc/Controllers/Subject/ContentDeletionGuard.php:100`
- `inc/DTO/Course/GradebookEntryDTO.php:7`
- `inc/Enums/Course/GradeBadge.php:17`
- `inc/Enums/Log/EntityType.php:10`
- `inc/Enums/Log/OperationType.php:26`
- `inc/Enums/Wp/AjaxHook.php:366`
- `inc/Modules/AdSync/templates/settings-section.php:60`
- `inc/Modules/DaData/templates/settings-section.php:42`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:46`
- `inc/Modules/VideoLibrary/templates/settings-section.php:46`
- `inc/Services/Course/AssessmentGradeSource.php:10`
- `inc/Services/Course/JournalService.php:43`
- `inc/Services/Course/PassedWorksService.php:11`
- `inc/Services/Course/StudentSummaryService.php:10`
- `inc/Services/Course/SubmissionGradeSource.php:9`
- `inc/Services/Profile/Learner/LearnerPerformanceSection.php:9`
- `templates/admin/components/UI/badge.php:3`
- `templates/admin/components/UI/ui_renderers.php:12`
- `templates/admin/components/ajax-tables/task-ajax-table.php:24`
- `templates/admin/components/modals/help-modal.php:34`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:155`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:102`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:123`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:123`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:115`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:90`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:132`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:51`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:64`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:360`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:210`
- `templates/admin/dashboard.php:52`
- `templates/admin/groups.php:148`
- `templates/frontend/exam-signup.php:225`
- `templates/frontend/lesson-player/partials/step-assessment.php:67`
- `templates/frontend/lesson-player/partials/step-broadcast.php:44`
- `templates/frontend/lesson-player/partials/step-text.php:22`
- `templates/frontend/lesson-player/partials/step-video.php:31`
- `templates/frontend/lesson-player/partials/teacher-work.php:37`
- `templates/frontend/partials/filter-group.php:30`
- `templates/frontend/profile.php:81`

</details>

<details><summary>.js · 26</summary>

- `inc/Modules/VideoLibrary/assets/admin.js:101`
- `src/js/admin/modules/picker.js:57`
- `src/js/admin/modules/ui-helpers.js:7`
- `src/js/admin/services/course-builder.js:320`
- `src/js/admin/services/ref-selector.js:263`
- `src/js/admin/services/slot-builder.js:533`
- `src/js/admin/services/step-editor.js:207`
- `src/js/admin/services/tables/groups-table.js:10`
- `src/js/common/common.js:2`
- `src/js/common/components/badge.js:1`
- `src/js/frontend/components/code-block.js:113`
- `src/js/frontend/components/filter-section.js:6`
- `src/js/profile/dashboard.js:303`
- `src/js/profile/exams/exam-common.js:63`
- `src/js/profile/exams/exam-conduct.js:3`
- `src/js/profile/exams/exam-results.js:3`
- `src/js/profile/journal.js:4`
- `src/js/profile/ktp.js:166`
- `src/js/profile/ktp/ktp-templates.js:16`
- `src/js/profile/learner.js:583`
- `src/js/profile/notifications.js:2`
- `src/js/profile/substitutions.js:156`
- `src/js/profile/summary.js:237`
- `src/js/profile/work-card.js:17`
- `src/js/profile/work-review.js:182`
- `src/js/profile/works.js:22`

</details>

<details><summary>.scss · 31</summary>

- `src/scss/admin/_mixins.scss:144`
- `src/scss/admin/_variables.scss:31`
- `src/scss/admin/components/_application-status.scss:5`
- `src/scss/admin/components/_consents.scss:66`
- `src/scss/admin/components/_course-builder.scss:193`
- `src/scss/admin/components/_email-templates.scss:42`
- `src/scss/admin/components/_groups-table.scss:62`
- `src/scss/admin/components/_ref-selector.scss:134`
- `src/scss/admin/components/_step-editor.scss:62`
- `src/scss/admin/components/modal/_redirect-box.scss:118`
- `src/scss/common/common.scss:2`
- `src/scss/common/components/_badge.scss:4`
- `src/scss/frontend/components/_exam-signup.scss:231`
- `src/scss/frontend/components/all-tasks/_filters.scss:76`
- `src/scss/player/components/_preview.scss:8`
- `src/scss/player/components/_step-work.scss:199`
- `src/scss/player/components/_types.scss:23`
- `src/scss/profile/components/_activity.scss:181`
- `src/scss/profile/components/_buttons.scss:27`
- `src/scss/profile/components/_dashboard.scss:45`
- `src/scss/profile/components/_exams.scss:245`
- `src/scss/profile/components/_journal.scss:144`
- `src/scss/profile/components/_ktp.scss:14`
- `src/scss/profile/components/_notifications.scss:2`
- `src/scss/profile/components/_roster.scss:57`
- `src/scss/profile/components/_student-courses.scss:85`
- `src/scss/profile/components/_substitutions.scss:163`
- `src/scss/profile/components/_summary.scss:136`
- `src/scss/profile/components/_work-card.scss:27`
- `src/scss/profile/components/_works.scss:36`
- `src/scss/shared/cabinet/_ui.scss:173`

</details>


## Card / Empty

Поиск: `[-_]card\b|render_fs_card|emptyState|no-items|render_fs_empty` без учёта регистра.

<details><summary>.php · 64</summary>

- `inc/Modules/AdSync/templates/settings-section.php:33`
- `inc/Modules/DaData/templates/settings-section.php:22`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:24`
- `inc/Modules/VideoLibrary/templates/access-log.php:56`
- `inc/Modules/VideoLibrary/templates/settings-section.php:30`
- `inc/Services/Exam/ExamHoldService.php:203`
- `inc/Services/Media/ArticleImageMarkup.php:30`
- `inc/Services/Profile/Learner/LearnerPerformanceSection.php:74`
- `inc/Services/Subject/ArticleContentService.php:373`
- `templates/admin/boilerplates/boilerplate-list.php:32`
- `templates/admin/components/UI/ui_renderers.php:31`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:105`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:54`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:89`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:67`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:85`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:81`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:70`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:103`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:86`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:50`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:48`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:27`
- `templates/admin/components/tabs/settings-tabs/settings-4-email-templates.php:66`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:32`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:60`
- `templates/admin/components/tabs/settings-tabs/settings-7-config.php:38`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:30`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:45`
- `templates/admin/components/tabs/settings-tabs/settings-home-layout.php:24`
- `templates/admin/components/tabs/settings-tabs/settings-ranking-subjects.php:6`
- `templates/admin/components/tabs/settings-tabs/settings-ranking.php:13`
- `templates/admin/components/tabs/subject-tabs/subject-5-task-manager.php:62`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:70`
- `templates/admin/components/tabs/userlist-tabs/userlist-1-applications.php:233`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:169`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:108`
- `templates/admin/components/tabs/userlist-tabs/userlist-4-teachers.php:87`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:222`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:184`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:131`
- `templates/admin/dashboard.php:46`
- `templates/admin/groups.php:121`
- `templates/admin/print-center.php:47`
- `templates/frontend/apply.php:17`
- `templates/frontend/auth-page.php:27`
- `templates/frontend/exam-entry.php:55`
- `templates/frontend/exam-result.php:54`
- `templates/frontend/exam-signup-public.php:6`
- `templates/frontend/exam-signup.php:14`
- `templates/frontend/join.php:46`
- `templates/frontend/link-unavailable.php:20`
- `templates/frontend/partials/all-tasks-body.php:10`
- `templates/frontend/partials/article-task-card.php:10`
- `templates/frontend/partials/articles-carousel.php:9`
- `templates/frontend/partials/exam-review.php:50`
- `templates/frontend/partials/filters-side.php:21`
- `templates/frontend/single-task.php:131`
- `templates/frontend/subject/articles.php:89`
- `templates/frontend/subject/courses.php:29`
- `templates/frontend/subject/exams.php:50`

</details>

<details><summary>.js · 37</summary>

- `src/js/admin/admin.js:87`
- `src/js/admin/managers/enrollment/room-modal-manager.js:129`
- `src/js/admin/services/module-toggle.js:24`
- `src/js/admin/services/settings/config-settings.js:81`
- `src/js/admin/services/settings/email-template-settings.js:62`
- `src/js/admin/services/settings/ranking-settings.js:37`
- `src/js/admin/services/task-bulk-edit.js:210`
- `src/js/assessment/exam-finish-dialog.js:8`
- `src/js/frontend/components/article-carousel.js:17`
- `src/js/frontend/components/article-catalog.js:29`
- `src/js/frontend/components/article-task-card.js:4`
- `src/js/frontend/components/task-card.js:26`
- `src/js/frontend/frontend.js:5`
- `src/js/frontend/services/all-tasks-page.js:3`
- `src/js/profile/activity.js:17`
- `src/js/profile/dashboard.js:14`
- `src/js/profile/exams/exam-common.js:7`
- `src/js/profile/exams/exam-conduct.js:11`
- `src/js/profile/exams/exam-payments.js:8`
- `src/js/profile/exams/exam-plan.js:12`
- `src/js/profile/exams/exam-results.js:3`
- `src/js/profile/exams/exam-stats.js:8`
- `src/js/profile/exams/learner-exams.js:173`
- `src/js/profile/groups.js:10`
- `src/js/profile/home-customization.js:105`
- `src/js/profile/journal.js:13`
- `src/js/profile/ktp.js:19`
- `src/js/profile/ktp/ktp-templates.js:6`
- `src/js/profile/learner.js:10`
- `src/js/profile/notifications.js:229`
- `src/js/profile/schedule-view.js:22`
- `src/js/profile/substitutions.js:8`
- `src/js/profile/summary.js:13`
- `src/js/profile/teacher-courses.js:36`
- `src/js/profile/utils.js:6`
- `src/js/profile/work-card.js:9`
- `src/js/profile/works.js:18`

</details>

<details><summary>.scss · 44</summary>

- `src/scss/admin/components/_card.scss:9`
- `src/scss/admin/components/_modules-dashboard.scss:23`
- `src/scss/admin/components/_print-center.scss:17`
- `src/scss/admin/components/_tables.scss:251`
- `src/scss/assessment/components/_hybrid.scss:85`
- `src/scss/frontend/_mixins.scss:43`
- `src/scss/frontend/_variables.scss:148`
- `src/scss/frontend/components/_all-tasks.scss:12`
- `src/scss/frontend/components/_apply-form.scss:28`
- `src/scss/frontend/components/_article.scss:11`
- `src/scss/frontend/components/_articles-page.scss:9`
- `src/scss/frontend/components/_auth-page.scss:39`
- `src/scss/frontend/components/_carousel.scss:38`
- `src/scss/frontend/components/_exam-result.scss:4`
- `src/scss/frontend/components/_exam-signup.scss:4`
- `src/scss/frontend/components/_join-form.scss:8`
- `src/scss/frontend/components/_nav.scss:12`
- `src/scss/frontend/components/_report-error.scss:67`
- `src/scss/frontend/components/_sidebar.scss:15`
- `src/scss/frontend/components/_subject-page.scss:41`
- `src/scss/frontend/components/_task-content.scss:26`
- `src/scss/frontend/components/all-tasks/_filters.scss:14`
- `src/scss/frontend/components/all-tasks/_states.scss:8`
- `src/scss/frontend/components/all-tasks/_task-card.scss:11`
- `src/scss/frontend/components/article/_nav.scss:63`
- `src/scss/frontend/components/article/_prose.scss:130`
- `src/scss/frontend/components/article/_shell.scss:56`
- `src/scss/frontend/components/article/_task-card.scss:8`
- `src/scss/frontend/components/article/_toc.scss:7`
- `src/scss/player/components/_card.scss:7`
- `src/scss/profile/components/_activity.scss:23`
- `src/scss/profile/components/_card.scss:7`
- `src/scss/profile/components/_dashboard.scss:71`
- `src/scss/profile/components/_exams.scss:473`
- `src/scss/profile/components/_ktp.scss:104`
- `src/scss/profile/components/_notifications.scss:26`
- `src/scss/profile/components/_substitutions.scss:36`
- `src/scss/profile/components/_summary.scss:151`
- `src/scss/profile/components/_work-card.scss:4`
- `src/scss/profile/components/_works.scss:158`
- `src/scss/profile/profile.scss:28`
- `src/scss/shared/_content-tables.scss:30`
- `src/scss/shared/_tokens.scss:111`
- `src/scss/shared/cabinet/_ui.scss:184`

</details>


## Tabs / Navigation

Поиск: `nav-tab|tablist|aria-selected|segmented|<nav|accordion` без учёта регистра.

<details><summary>.php · 18</summary>

- `templates/admin/components/bank-notice.php:26`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:56`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:27`
- `templates/admin/components/modals/enrollment/applications/application-view-modal.php:23`
- `templates/admin/components/modals/enrollment/archive-view-modal.php:22`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:65`
- `templates/admin/learning/bank-landing.php:43`
- `templates/admin/logs.php:84`
- `templates/admin/settings.php:72`
- `templates/admin/subject.php:63`
- `templates/admin/userlist.php:58`
- `templates/frontend/lesson-player/partials/rail.php:20`
- `templates/frontend/partials/all-tasks-body.php:215`
- `templates/frontend/partials/article-nav.php:35`
- `templates/frontend/partials/breadcrumbs.php:24`
- `templates/frontend/partials/exam-review.php:41`
- `templates/frontend/single-article.php:56`
- `templates/frontend/single-task.php:79`

</details>

<details><summary>.js · 22</summary>

- `src/js/admin/modals/enrollment/applications/application-enrollment-modal.js:6`
- `src/js/admin/modals/enrollment/applications/application-modal-base.js:78`
- `src/js/admin/modals/enrollment/applications/application-modal.js:19`
- `src/js/admin/modals/enrollment/applications/application-review-modal.js:20`
- `src/js/admin/modals/enrollment/applications/application-view-modal.js:73`
- `src/js/admin/modals/enrollment/archive-view-modal.js:78`
- `src/js/admin/services/print-center.js:144`
- `src/js/admin/services/settings/consent-settings.js:61`
- `src/js/admin/services/settings/ranking-settings.js:102`
- `src/js/admin/services/step-preview.js:94`
- `src/js/frontend/components/task-tabs.js:11`
- `src/js/profile/activity.js:218`
- `src/js/profile/app.js:27`
- `src/js/profile/dashboard.js:80`
- `src/js/profile/exams/exam-payments.js:61`
- `src/js/profile/exams/exam-results.js:171`
- `src/js/profile/exams/exam-review.js:72`
- `src/js/profile/learner.js:20`
- `src/js/profile/schedule-view.js:13`
- `src/js/profile/segmented.js:6`
- `src/js/profile/student-search.js:75`
- `src/js/profile/work-review.js:237`

</details>

<details><summary>.scss · 7</summary>

- `src/scss/admin/_variables.scss:12`
- `src/scss/admin/components/_consents.scss:14`
- `src/scss/admin/components/_learning-bank.scss:28`
- `src/scss/admin/components/_modal.scss:11`
- `src/scss/admin/components/modal/_accordion.scss:6`
- `src/scss/frontend/components/_task-widget.scss:372`
- `src/scss/profile/components/_buttons.scss:81`

</details>


## Avatar / Color

Поиск: `avatar|color-picker|subject-color|chiphtml` без учёта регистра.

<details><summary>.php · 20</summary>

- `inc/Callbacks/Settings/AvatarCallbacks.php:9`
- `inc/Callbacks/System/AdminCallbacks.php:29`
- `inc/Controllers/Settings/AvatarController.php:7`
- `inc/Core/Assets/AdminLocalizations.php:190`
- `inc/Enums/Settings/AvatarEntity.php:10`
- `inc/Enums/Settings/OptionName.php:72`
- `inc/Enums/Wp/AjaxHook.php:91`
- `inc/Enums/Wp/Nonce.php:89`
- `inc/Init.php:69`
- `inc/Managers/Course/CourseManager.php:138`
- `inc/Repositories/OptionsRepositories/AvatarsRepository.php:7`
- `inc/Services/Deletion/GroupDeletionHandler.php:22`
- `inc/Services/Deletion/SubjectDeletionCascadeHandler.php:15`
- `inc/Services/Profile/Learner/LearnerCoursesSection.php:166`
- `inc/Services/Profile/Learner/SelfPacedCourseCatalog.php:67`
- `inc/Services/Profile/ProfileViewResolver.php:19`
- `inc/Services/Profile/TeacherProfileView.php:231`
- `inc/Services/Shared/AvatarService.php:7`
- `templates/admin/components/tabs/settings-tabs/settings-10-avatars.php:12`
- `templates/admin/settings.php:29`

</details>

<details><summary>.js · 12</summary>

- `src/js/admin/admin.js:22`
- `src/js/admin/services/course-builder.js:220`
- `src/js/admin/services/settings/avatar-settings.js:33`
- `src/js/profile/app.js:5`
- `src/js/profile/exams/exam-plan.js:12`
- `src/js/profile/exams/exam-sources.js:39`
- `src/js/profile/learner.js:10`
- `src/js/profile/picker.js:6`
- `src/js/profile/summary.js:23`
- `src/js/profile/teacher-courses.js:11`
- `src/js/profile/utils.js:92`
- `src/js/profile/work-card.js:107`

</details>

<details><summary>.scss · 9</summary>

- `src/scss/admin/admin.scss:46`
- `src/scss/admin/components/_course-builder.scss:31`
- `src/scss/admin/components/_subject-color.scss:5`
- `src/scss/profile/components/_dashboard.scss:202`
- `src/scss/profile/components/_layout.scss:137`
- `src/scss/profile/components/_ranking.scss:39`
- `src/scss/profile/components/_student-courses.scss:54`
- `src/scss/shared/_chip-palette.scss:5`
- `src/scss/shared/_mantine.scss:23`

</details>


## Progress / Loading

Поиск: `<progress|progress-bar|spinner|aria-busy|skeleton|loading` без учёта регистра.

<details><summary>.php · 15</summary>

- `inc/Modules/VideoLibrary/Repositories/VideoAccessLogRepository.php:182`
- `inc/Services/Media/ArticleImageMarkup.php:28`
- `inc/Services/Shared/ThemeCompatService.php:30`
- `templates/admin/boilerplates/boilerplate-editor.php:99`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:222`
- `templates/admin/partials/legacy-import-form.php:72`
- `templates/frontend/apply-fields.php:337`
- `templates/frontend/assessment/attempt-shell-header.php:59`
- `templates/frontend/assessment/kege/entry.php:84`
- `templates/frontend/auth-page.php:72`
- `templates/frontend/lesson-player/player.php:189`
- `templates/frontend/partials/all-tasks-body.php:228`
- `templates/frontend/partials/article-nav.php:60`
- `templates/frontend/single-article.php:77`
- `templates/frontend/subject/articles.php:135`

</details>

<details><summary>.js · 39</summary>

- `inc/Modules/AdSync/assets/admin.js:117`
- `src/js/admin/managers/enrollment/person/parent-person-modal-manager.js:166`
- `src/js/admin/managers/enrollment/person/student-person-modal-manager.js:210`
- `src/js/admin/modals/bulk-pick-modal.js:90`
- `src/js/admin/modals/enrollment/academic-period-modal.js:186`
- `src/js/admin/modals/enrollment/applications/application-enrollment-modal.js:311`
- `src/js/admin/modals/enrollment/applications/application-modal-base.js:249`
- `src/js/admin/modals/enrollment/expel-modal.js:296`
- `src/js/admin/modals/enrollment/group-modal.js:233`
- `src/js/admin/modals/enrollment/room-modal.js:83`
- `src/js/admin/modals/subject-modal.js:210`
- `src/js/admin/modals/task-modal.js:212`
- `src/js/admin/modals/taxonomy-modal.js:211`
- `src/js/admin/modules/ui.js:123`
- `src/js/admin/modules/utils.js:47`
- `src/js/admin/services/course-builder.js:54`
- `src/js/admin/services/recent-posts.js:121`
- `src/js/admin/services/required-tax-guard.js:194`
- `src/js/admin/services/settings/ranking-settings.js:140`
- `src/js/admin/services/step-editors/inline-editor.js:89`
- `src/js/admin/services/step-preview.js:69`
- `src/js/admin/services/tables/posts-table.js:239`
- `src/js/admin/services/task-editor.js:140`
- `src/js/frontend/components/sidebar-articles.js:31`
- `src/js/frontend/services/apply-form.js:106`
- `src/js/frontend/services/exam-signup.js:94`
- `src/js/frontend/services/join-form.js:163`
- `src/js/profile/activity.js:107`
- `src/js/profile/dashboard.js:54`
- `src/js/profile/exams/exam-conduct.js:112`
- `src/js/profile/exams/exam-review.js:44`
- `src/js/profile/exams/learner-exams.js:84`
- `src/js/profile/ktp/ktp-individual.js:36`
- `src/js/profile/learner.js:51`
- `src/js/profile/notifications.js:271`
- `src/js/profile/substitutions.js:40`
- `src/js/profile/teacher-courses.js:59`
- `src/js/profile/work-review.js:73`
- `src/js/profile/works.js:77`

</details>

<details><summary>.scss · 16</summary>

- `src/scss/admin/components/_course-builder.scss:15`
- `src/scss/admin/components/_step-editor.scss:132`
- `src/scss/admin/components/_task-editor.scss:118`
- `src/scss/admin/components/_utilities.scss:32`
- `src/scss/frontend/_variables.scss:240`
- `src/scss/frontend/components/_apply-form.scss:183`
- `src/scss/frontend/components/_exam-signup.scss:85`
- `src/scss/frontend/components/all-tasks/_states.scss:29`
- `src/scss/frontend/components/article/_toc.scss:117`
- `src/scss/player/components/_shell.scss:241`
- `src/scss/profile/components/_base.scss:17`
- `src/scss/profile/components/_exams.scss:350`
- `src/scss/profile/components/_notifications.scss:61`
- `src/scss/profile/components/_rows.scss:40`
- `src/scss/profile/components/_work-review.scss:18`
- `src/scss/profile/components/_works.scss:121`

</details>


## Icons

Поиск: `<svg|dashicons|ico[A-Z][a-z]+\(|Icon::` без учёта регистра.

<details><summary>.php · 72</summary>

- `inc/Callbacks/Log/LogsCallbacks.php:86`
- `inc/Controllers/Builders/SubjectsMenuBuilder.php:96`
- `inc/Controllers/Course/LearningMenuController.php:96`
- `inc/Controllers/Person/ProfileController.php:124`
- `inc/Controllers/System/AdminController.php:125`
- `inc/Core/Assets/FrontendAssets.php:106`
- `inc/Enums/Ui/Icon.php:11`
- `inc/MetaBoxes/Fields/OrderItemsField.php:49`
- `inc/Modules/AdSync/templates/settings-section.php:160`
- `inc/Modules/ArticleBlocks/Enums/ArticleBlock.php:51`
- `inc/Modules/DaData/templates/settings-section.php:28`
- `inc/Modules/SmartCaptcha/templates/settings-section.php:30`
- `inc/Services/Task/TaskMetaService.php:137`
- `templates/admin/boilerplates/boilerplate-editor.php:81`
- `templates/admin/boilerplates/boilerplate-list.php:71`
- `templates/admin/components/UI/ui_renderers.php:216`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:62`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:31`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:33`
- `templates/admin/components/modals/enrollment/applications/application-view-modal.php:29`
- `templates/admin/components/modals/enrollment/archive-view-modal.php:28`
- `templates/admin/components/modals/enrollment/consent-definition-modal.php:10`
- `templates/admin/components/modals/enrollment/expel-modal.php:23`
- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:12`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:12`
- `templates/admin/components/modals/help-modal.php:14`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:94`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:75`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:56`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:77`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:73`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:62`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:78`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:78`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:168`
- `templates/admin/components/tabs/settings-tabs/settings-3-periods.php:78`
- `templates/admin/components/tabs/settings-tabs/settings-5-consents.php:65`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:35`
- `templates/admin/components/tabs/settings-tabs/settings-9-rooms.php:116`
- `templates/admin/components/tabs/subject-tabs/subject-4-taxonomies.php:55`
- `templates/admin/groups.php:28`
- `templates/admin/logs.php:75`
- `templates/frontend/apply-fields.php:43`
- `templates/frontend/assessment/attempt-shell-footer.php:23`
- `templates/frontend/assessment/attempt-shell-header.php:42`
- `templates/frontend/assessment/kege/exam.php:89`
- `templates/frontend/auth-page.php:45`
- `templates/frontend/exam-report.php:37`
- `templates/frontend/exam-result.php:103`
- `templates/frontend/exam-signup.php:68`
- `templates/frontend/join.php:75`
- `templates/frontend/lesson-player/partials/attach-file.php:24`
- `templates/frontend/lesson-player/partials/step-assessment.php:78`
- `templates/frontend/lesson-player/partials/step-broadcast.php:67`
- `templates/frontend/lesson-player/partials/step-video.php:64`
- `templates/frontend/lesson-player/partials/step-work.php:101`
- `templates/frontend/lesson-player/partials/teacher-solution.php:34`
- `templates/frontend/lesson-player/partials/teacher-work.php:33`
- `templates/frontend/lesson-player/partials/video-chrome.php:28`
- `templates/frontend/lesson-player/player.php:129`
- `templates/frontend/partials/all-tasks-body.php:54`
- `templates/frontend/partials/article-nav.php:68`
- `templates/frontend/partials/article-task-card.php:33`
- `templates/frontend/partials/articles-carousel.php:38`
- `templates/frontend/partials/exam-review.php:94`
- `templates/frontend/partials/filter-group.php:33`
- `templates/frontend/partials/filters-side.php:27`
- `templates/frontend/profile.php:40`
- `templates/frontend/single-article.php:61`
- `templates/frontend/single-task.php:85`
- `templates/frontend/subject/articles.php:37`

</details>

<details><summary>.js · 60</summary>

- `inc/Modules/ArticleBlocks/assets/task-context.js:49`
- `src/js/admin/modals/enrollment/applications/application-modal-base.js:148`
- `src/js/admin/modals/enrollment/expel-modal.js:185`
- `src/js/admin/modules/utils.js:64`
- `src/js/admin/services/course-builder.js:29`
- `src/js/admin/services/import-csv.js:305`
- `src/js/admin/services/slot-builder.js:160`
- `src/js/admin/services/step-editor.js:157`
- `src/js/admin/services/step-editors/inline-editor.js:123`
- `src/js/admin/services/step-editors/ref-editor.js:35`
- `src/js/admin/services/step-preview.js:100`
- `src/js/admin/services/tables/logs-table.js:190`
- `src/js/common/components/copy-button.js:8`
- `src/js/common/components/toggle-secret.js:8`
- `src/js/common/icons.js:6`
- `src/js/frontend/components/article-toc.js:112`
- `src/js/frontend/components/code-block.js:121`
- `src/js/frontend/components/task-card.js:40`
- `src/js/frontend/components/task-widget.js:28`
- `src/js/frontend/services/assessment.js:462`
- `src/js/player/icons.js:50`
- `src/js/player/shell.js:20`
- `src/js/player/work-retry.js:50`
- `src/js/profile/activity.js:111`
- `src/js/profile/app.js:129`
- `src/js/profile/course-tabs.js:97`
- `src/js/profile/dashboard.js:197`
- `src/js/profile/exams/exam-common.js:57`
- `src/js/profile/exams/exam-conduct.js:101`
- `src/js/profile/exams/exam-payments.js:40`
- `src/js/profile/exams/exam-plan.js:41`
- `src/js/profile/exams/exam-results.js:70`
- `src/js/profile/exams/exam-review.js:94`
- `src/js/profile/exams/exam-row-filters.js:34`
- `src/js/profile/exams/exam-sources.js:65`
- `src/js/profile/exams/exam-stats.js:43`
- `src/js/profile/groups.js:135`
- `src/js/profile/home-customization.js:7`
- `src/js/profile/journal.js:228`
- `src/js/profile/ktp.js:167`
- `src/js/profile/ktp/ktp-individual.js:59`
- `src/js/profile/ktp/ktp-offschedule-modal.js:40`
- `src/js/profile/ktp/ktp-popovers.js:153`
- `src/js/profile/ktp/ktp-templates.js:29`
- `src/js/profile/learner-home-tiles.js:78`
- `src/js/profile/learner.js:144`
- `src/js/profile/menu-customization.js:26`
- `src/js/profile/notifications.js:231`
- `src/js/profile/picker.js:9`
- `src/js/profile/ranking.js:35`
- `src/js/profile/scroll-chrome.js:67`
- `src/js/profile/segmented.js:18`
- `src/js/profile/student-search.js:15`
- `src/js/profile/substitutions.js:282`
- `src/js/profile/summary.js:374`
- `src/js/profile/teacher-courses.js:54`
- `src/js/profile/utils.js:180`
- `src/js/profile/work-card.js:20`
- `src/js/profile/work-review.js:173`
- `src/js/profile/works.js:276`

</details>

<details><summary>.scss · 15</summary>

- `src/scss/admin/components/_buttons.scss:27`
- `src/scss/admin/components/_config.scss:32`
- `src/scss/admin/components/_icons.scss:3`
- `src/scss/admin/components/_tables.scss:117`
- `src/scss/admin/components/modal/_accordion.scss:44`
- `src/scss/admin/components/modal/_editable-field.scss:36`
- `src/scss/admin/components/modal/_expel.scss:17`
- `src/scss/admin/components/modal/_redirect-box.scss:39`
- `src/scss/common/components/_secret-fields.scss:42`
- `src/scss/frontend/_mixins.scss:130`
- `src/scss/frontend/components/_apply-form.scss:66`
- `src/scss/frontend/components/_auth-page.scss:61`
- `src/scss/frontend/components/_exam-signup.scss:223`
- `src/scss/frontend/components/_join-form.scss:61`
- `src/scss/shared/_common-condition.scss:7`

</details>


## Date / Time

Поиск: `type=["'](date|time|datetime-local)|datepicker|timepicker` без учёта регистра.

<details><summary>.php · 22</summary>

- `inc/Modules/VideoLibrary/templates/access-log.php:44`
- `templates/admin/components/modals/enrollment/academic-period-modal.php:27`
- `templates/admin/components/modals/enrollment/applications/application-enrollment-modal.php:186`
- `templates/admin/components/modals/enrollment/applications/application-modal.php:117`
- `templates/admin/components/modals/enrollment/applications/application-review-modal.php:78`
- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:112`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:138`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:79`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:60`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:73`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:73`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:41`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:65`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:61`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:50`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:66`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:74`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:66`
- `templates/admin/components/tabs/settings-tabs/settings-exams.php:90`
- `templates/frontend/apply-fields.php:159`
- `templates/frontend/join.php:182`

</details>

<details><summary>.js · 10</summary>

- `src/js/admin/modals/enrollment/academic-period-modal.js:249`
- `src/js/admin/modals/enrollment/applications/application-enrollment-modal.js:107`
- `src/js/profile/exams/exam-event-form.js:57`
- `src/js/profile/exams/exam-session-actions.js:66`
- `src/js/profile/exams/exam-session-form.js:74`
- `src/js/profile/indi-modal.js:70`
- `src/js/profile/ktp/ktp-calendar-model.js:118`
- `src/js/profile/ktp/ktp-offschedule-modal.js:41`
- `src/js/profile/ktp/ktp-popovers.js:45`
- `src/js/profile/substitutions.js:116`

</details>

<details><summary>.scss · 4</summary>

- `src/scss/admin/components/_logs.scss:20`
- `src/scss/common/components/_validation.scss:21`
- `src/scss/frontend/components/_apply-form.scss:76`
- `src/scss/frontend/components/_join-form.scss:70`

</details>


## Upload / Media

Поиск: `type=["']file|wp\.media|dropzone|file-upload` без учёта регистра.

<details><summary>.php · 6</summary>

- `inc/Core/Assets/AdminScreenContext.php:114`
- `templates/admin/components/tabs/settings-tabs/settings-1-subjects-manager.php:35`
- `templates/admin/components/tabs/settings-tabs/settings-6-import.php:133`
- `templates/admin/components/tabs/subject-tabs/subject-6-task-bulk.php:45`
- `templates/admin/partials/legacy-import-form.php:20`
- `templates/frontend/assessment/partials/attempt-question.php:105`

</details>

<details><summary>.js · 8</summary>

- `src/js/admin/modals/lecture-image-modal.js:13`
- `src/js/admin/services/course-builder.js:234`
- `src/js/admin/services/settings/avatar-settings.js:129`
- `src/js/admin/services/step-editors/inline-editor.js:211`
- `src/js/admin/services/step-editors/lecture-blocks.js:123`
- `src/js/admin/services/step-editors/video-editor.js:61`
- `src/js/admin/services/task-fields.js:244`
- `src/js/profile/exams/exam-scan.js:14`

</details>

<details><summary>.scss · 1</summary>

- `src/scss/admin/components/_import.scss:6`

</details>


## Copy / Secret

Поиск: `copy-button|clipboard|toggle-secret|secret-field` без учёта регистра.

<details><summary>.php · 4</summary>

- `templates/admin/components/modals/enrollment/person/parent-person-modal.php:12`
- `templates/admin/components/modals/enrollment/person/student-person-modal.php:12`
- `templates/frontend/apply-fields.php:251`
- `templates/frontend/auth-page.php:50`

</details>

<details><summary>.js · 16</summary>

- `src/js/admin/managers/enrollment/archive-view-modal-manager.js:20`
- `src/js/admin/services/exam-guest-link.js:7`
- `src/js/admin/services/print-center.js:344`
- `src/js/admin/services/settings/config-settings.js:91`
- `src/js/admin/services/tables/applications-table.js:24`
- `src/js/common/common.js:3`
- `src/js/common/components/copy-button.js:1`
- `src/js/common/components/toggle-secret.js:5`
- `src/js/common/utils.js:184`
- `src/js/frontend/components/code-block.js:72`
- `src/js/kege/kege-exam.js:627`
- `src/js/profile/exams/exam-conduct.js:602`
- `src/js/profile/exams/exam-results.js:21`
- `src/js/profile/exams/exam-sources.js:15`
- `src/js/profile/new-tab.js:9`
- `src/js/profile/work-review.js:17`

</details>

<details><summary>.scss · 8</summary>

- `src/scss/admin/components/_auth-manager.scss:29`
- `src/scss/common/common.scss:4`
- `src/scss/common/components/_clipboard-fallback.scss:2`
- `src/scss/common/components/_secret-fields.scss:4`
- `src/scss/frontend/_mixins.scss:114`
- `src/scss/frontend/components/_apply-form.scss:86`
- `src/scss/frontend/components/_auth-page.scss:75`
- `src/scss/shared/cabinet/_theme.scss:23`

</details>


## Search / Validation

Поиск: `type=["']search|search-box|aria-invalid|validation-|field-error` без учёта регистра.

<details><summary>.php · 13</summary>

- `inc/Modules/VideoLibrary/templates/access-log.php:43`
- `templates/admin/components/modals/bulk-pick-modal.php:31`
- `templates/admin/components/modals/enrollment/group-students-modal.php:22`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:52`
- `templates/admin/components/tabs/logs-tabs/logs-12-attention.php:60`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:44`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:48`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:109`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:69`
- `templates/admin/components/tabs/userlist-tabs/userlist-6-leads.php:139`
- `templates/frontend/exam-signup.php:121`
- `templates/frontend/partials/all-tasks-body.php:59`
- `templates/frontend/subject/articles.php:42`

</details>

<details><summary>.js · 15</summary>

- `src/js/admin/modals/subject-modal.js:20`
- `src/js/admin/modals/taxonomy-modal.js:17`
- `src/js/admin/services/task-fields.js:6`
- `src/js/common/common.js:6`
- `src/js/common/validation-manager.js:7`
- `src/js/frontend/components/article-catalog.js:241`
- `src/js/frontend/frontend.js:12`
- `src/js/frontend/services/apply-form.js:15`
- `src/js/frontend/services/exam-signup-tracking.js:45`
- `src/js/frontend/services/exam-signup.js:9`
- `src/js/frontend/services/form-tracker.js:21`
- `src/js/frontend/services/join-form.js:6`
- `src/js/profile/exams/exam-conduct.js:866`
- `src/js/profile/exams/exam-row-filters.js:35`
- `src/js/profile/student-search.js:16`

</details>

<details><summary>.scss · 3</summary>

- `src/scss/admin/components/_logs.scss:21`
- `src/scss/common/components/_validation.scss:4`
- `src/scss/frontend/components/all-tasks/_toolbar.scss:112`

</details>


## Rich text / Math

Поиск: `tinymce|wp_editor|katex|mathjax|code-block` без учёта регистра.

<details><summary>.php · 26</summary>

- `inc/Controllers/Builders/TaskDataBuilder.php:149`
- `inc/Controllers/System/AdminFooterModalsController.php:74`
- `inc/Controllers/Task/TaskEditorButtonsController.php:14`
- `inc/Core/Assets/AdminAssets.php:55`
- `inc/Core/Assets/AdminScreenContext.php:136`
- `inc/Core/Assets/BundleLoader.php:17`
- `inc/Core/Assets/FrontendAssets.php:56`
- `inc/Core/Assets/PublicContentAssets.php:37`
- `inc/Core/Enqueue.php:29`
- `inc/DTO/Task/TaskContentDTO.php:13`
- `inc/Init.php:223`
- `inc/MetaBoxes/Fields/ConditionField.php:55`
- `inc/MetaBoxes/Fields/EditorField.php:10`
- `inc/MetaBoxes/Fields/HintField.php:28`
- `inc/MetaBoxes/Templates/TaskTextSolution.php:32`
- `inc/Modules/ArticleBlocks/Controllers/ArticleBlocksEditorController.php:31`
- `inc/Modules/ArticleBlocks/Services/ArticleBlockRenderer.php:26`
- `inc/Services/Subject/ArticleContentService.php:43`
- `inc/Services/Task/ConditionHtmlNormalizer.php:26`
- `inc/Services/Task/LatexPageShortcodeService.php:58`
- `inc/Services/Task/TaskMetaService.php:34`
- `inc/Shared/SafeHtml.php:16`
- `inc/Shared/Traits/Sanitizer.php:22`
- `templates/admin/boilerplates/boilerplate-editor.php:52`
- `templates/frontend/lesson-player/partials/teacher-solution.php:59`
- `templates/frontend/partials/exam-review.php:122`

</details>

<details><summary>.js · 12</summary>

- `src/js/admin/services/boilerplates.js:8`
- `src/js/admin/services/problem-bank-fields.js:6`
- `src/js/admin/services/step-editor.js:103`
- `src/js/admin/services/step-editors/inline-editor.js:2`
- `src/js/admin/services/step-editors/lecture-blocks.js:14`
- `src/js/frontend/frontend.js:10`
- `src/js/frontend/services/all-tasks-page.js:6`
- `src/js/player/player.js:15`
- `src/js/profile/exams/exam-review.js:16`
- `src/js/profile/work-review.js:18`
- `src/js/tinymce/editor-blocks.js:2`
- `src/js/tinymce/task-editor-buttons.js:2`

</details>

<details><summary>.scss · 9</summary>

- `src/scss/frontend/_variables.scss:14`
- `src/scss/frontend/frontend.scss:10`
- `src/scss/player/components/_step-task.scss:560`
- `src/scss/player/player.scss:19`
- `src/scss/profile/profile.scss:9`
- `src/scss/shared/_code-block.scss:5`
- `src/scss/shared/_content-lists.scss:2`
- `src/scss/shared/_content-tables.scss:2`
- `src/scss/shared/_tokens.scss:103`

</details>


## Drag / Order

Поиск: `draggable|dragstart|sortable|dragover|drag-fill` без учёта регистра.

<details><summary>.php · 23</summary>

- `inc/Controllers/Problems/ProblemsController.php:71`
- `inc/MetaBoxes/Fields/DragFillField.php:35`
- `inc/Modules/ArticleBlocks/Builders/ElementMapBuilder.php:183`
- `inc/Modules/VideoLibrary/templates/access-log.php:67`
- `inc/Services/Log/LogNameResolver.php:189`
- `templates/admin/components/ajax-tables/task-ajax-table.php:14`
- `templates/admin/components/tabs/logs-tabs/logs-0-entity-audit.php:113`
- `templates/admin/components/tabs/logs-tabs/logs-1-audit.php:92`
- `templates/admin/components/tabs/logs-tabs/logs-10-content-reports.php:59`
- `templates/admin/components/tabs/logs-tabs/logs-11-exams.php:91`
- `templates/admin/components/tabs/logs-tabs/logs-2-pii.php:73`
- `templates/admin/components/tabs/logs-tabs/logs-3-export.php:90`
- `templates/admin/components/tabs/logs-tabs/logs-4-data-change.php:86`
- `templates/admin/components/tabs/logs-tabs/logs-5-consent-change.php:75`
- `templates/admin/components/tabs/logs-tabs/logs-6-email.php:91`
- `templates/admin/components/tabs/logs-tabs/logs-8-auth.php:108`
- `templates/admin/components/tabs/logs-tabs/logs-9-errors.php:91`
- `templates/admin/components/tabs/userlist-tabs/userlist-1-applications.php:196`
- `templates/admin/components/tabs/userlist-tabs/userlist-2-students.php:145`
- `templates/admin/components/tabs/userlist-tabs/userlist-3-parents.php:93`
- `templates/admin/components/tabs/userlist-tabs/userlist-5-archive.php:47`
- `templates/admin/components/tabs/userlist-tabs/userlist-7-exam-guests.php:112`
- `templates/frontend/lesson-player/partials/teacher-solution.php:39`

</details>

<details><summary>.js · 14</summary>

- `src/js/admin/services/course-builder.js:409`
- `src/js/admin/services/ref-selector.js:85`
- `src/js/admin/services/slot-builder.js:414`
- `src/js/admin/services/step-editor.js:155`
- `src/js/admin/services/task-dashboard.js:7`
- `src/js/admin/services/task-fields.js:8`
- `src/js/common/tile-board-view.js:17`
- `src/js/common/tile-board.js:4`
- `src/js/frontend/components/task-widget.js:555`
- `src/js/profile/exams/exam-results.js:62`
- `src/js/profile/home-customization.js:10`
- `src/js/profile/ktp.js:421`
- `src/js/profile/ktp/ktp-templates.js:23`
- `src/js/profile/menu-customization.js:4`

</details>

<details><summary>.scss · 5</summary>

- `src/scss/admin/components/_course-builder.scss:301`
- `src/scss/admin/components/_tables.scss:111`
- `src/scss/admin/components/_task-fields.scss:116`
- `src/scss/frontend/components/_task-widget.scss:207`
- `src/scss/player/components/_step-task.scss:429`

</details>


## Timer / Countdown

Поиск: `countdown|exam-timer|timer-bar` без учёта регистра.

<details><summary>.php · 10</summary>

- `inc/Controllers/Exam/WooExamController.php:80`
- `inc/DTO/Profile/LearnerDashboardDTO.php:39`
- `inc/Services/Exam/Payment/WooExamAdapter.php:84`
- `inc/Services/Profile/Learner/ExamCountdownSection.php:10`
- `inc/Services/Profile/LearnerService.php:9`
- `templates/frontend/apply-fields.php:323`
- `templates/frontend/assessment/attempt.php:57`
- `templates/frontend/assessment/ege-computer.php:90`
- `templates/frontend/lesson-player/locked.php:6`
- `templates/frontend/lesson-player/player.php:296`

</details>

<details><summary>.js · 9</summary>

- `src/js/frontend/components/lesson-countdown.js:4`
- `src/js/frontend/frontend.js:11`
- `src/js/frontend/services/apply-form.js:112`
- `src/js/frontend/services/assessment.js:61`
- `src/js/frontend/services/exam-signup.js:37`
- `src/js/frontend/services/login-form.js:140`
- `src/js/kege/kege-exam.js:8`
- `src/js/player/player.js:14`
- `src/js/profile/learner-home-tiles.js:21`

</details>

<details><summary>.scss · 3</summary>

- `src/scss/frontend/components/_apply-form.scss:146`
- `src/scss/frontend/components/_lesson-player.scss:205`
- `src/scss/player/components/_shell.scss:310`

</details>


## Steps / Tiles

Поиск: `tile-board|stat-tile|step-nav|ege-nav|task-nav` без учёта регистра.

<details><summary>.php · 4</summary>

- `templates/frontend/assessment/kege/entry.php:88`
- `templates/frontend/assessment/kege/exam.php:230`
- `templates/frontend/partials/article-nav.php:6`
- `templates/frontend/single-task.php:79`

</details>

<details><summary>.js · 8</summary>

- `src/js/assessment/assessment.js:8`
- `src/js/assessment/ege-navigator.js:8`
- `src/js/common/tile-board-view.js:4`
- `src/js/frontend/components/task-widget.js:24`
- `src/js/profile/exams/exam-conduct.js:3`
- `src/js/profile/exams/exam-stats.js:5`
- `src/js/profile/home-customization.js:77`
- `src/js/profile/learner.js:612`

</details>

<details><summary>.scss · 10</summary>

- `src/scss/assessment/assessment.scss:23`
- `src/scss/assessment/components/_ege-nav.scss:3`
- `src/scss/frontend/components/_layout.scss:105`
- `src/scss/frontend/components/_nav.scss:11`
- `src/scss/kege/_variables.scss:14`
- `src/scss/kege/components/_base.scss:101`
- `src/scss/kege/components/_exam.scss:34`
- `src/scss/kege/components/_finish.scss:24`
- `src/scss/profile/components/_dashboard.scss:67`
- `src/scss/profile/components/_exams.scss:245`

</details>
