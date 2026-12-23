# Общая тема кабинета — карта токенов в коде

## Границы

- По уточнению пользователя 21.12.2026 после проверки прототипа общая тема
  и параметры компонентов остаются только в SCSS. Редактор, серверная
  конфигурация и динамический издатель темы удалены; экспериментальная
  опция не читается. Изменение дизайна выполняется правкой источников и сборкой.
- Manage и Learn используют изолированный бандл profile. Плеер и обычные/
  гибридные экзамены используют общий shared/cabinet/_theme.scss в бандлах
  player и assessment. Локальные особенности задаются в соответствующих
  SCSS-компонентах, например горизонтальный отступ карточек Manage.
- КЕГЭ имеет собственный словарь и не входит в эту тему.
- WordPress, публичные страницы, внешний WooCommerce, внешние плагины и
  пользовательские HTML-условия не входят в область общей темы. Логотип,
  аватары и цвета предметов остаются пользовательскими настройками.

## Карта общего словаря

Источник истины: src/scss/shared/cabinet/_theme.scss и исходные шкалы
src/scss/shared/_mantine.scss, _tokens.scss. Ключи ниже соответствуют
CSS-переменным без префикса --.

| Группа | Ключи | Источник и назначение |
|---|---|---|
| Акцент | accent, accent-600, accent-700, accent-soft, accent-soft-2, accent-soft-3 | indigo 8/9/9/0/1/0; кнопки, навигация, фокус, выделение строки |
| Поверхности | bg, surface, surface-2, surface-head, surface-stripe, table-line, line, line-2, line-3 | gray 1, white, gray 0/2/0/7/2/1/3; фон, карточки, таблицы контента, разделители |
| Текст | ink, ink-2, ink-inverse, muted, muted-2 | gray 9/7, white, gray 7/6; основной, вторичный, инверсный текст и иконки |
| Успех | ok, ok-soft, ok-soft-2, ok-line, ok-ink, ok-text, toast-ok | fs-ok (green-7), green 0/0/2, teal 9/9, green 4 |
| Ошибка | err, err-hover, err-soft, err-line, err-ink, err-text | fs-danger (red-8), red 9/0/2/9/9 |
| Ожидание | wait, wait-ink, wait-soft, wait-line, wait-text, wait-accent | orange-9, ссылка на wait, yellow 0/2, dark-6, fs-warning (yellow-6) |
| Расписание и журнал | good-bg, good-bg-soft, warn-bg, warn-ink, indi-bg, indi-ink, t-zachet, t-zachet-soft, holiday-bg, holiday-border, holiday-tag-bg | ссылки на ok-soft/ok-soft-2, orange 0/9, teal 0/9, violet 7/0, red 0/2/1 |
| Аватары | ava-from, ava-to | indigo-5, violet-7; только подложка буквенного аватара |
| Видео (Learn) | video-canvas, video-ink, video-ink-2 | dark-9, gray 4/2; видеоплеер |
| Геометрия | radius, radius-sm, radius-xs, button-radius, badge-height, badge-font-size, body-font-size, card-head-padding-y/x, journal-row-height, directory-cell-padding-y | 14/9/6, радиус кнопок наследует radius-sm; бейджи 26/12, текст 14, шапки 16/18 (Manage 16/16), журнал 34, таблицы 8 макетных px |
| Плитки статистики | tile-{tone}-ink/bg/tint, tile-gradient-opacity | исходные оттенки 9/1/0, интенсивность 100%; градиент только при наведении кликабельных плиток ученика |
| Тени | shadow-ink, shadow-strength, shadow-sm/md/lg/pop | gray-9, 100%, исходная геометрия и прозрачность |
| Работы | work-{independent,practice,homework,survey}-{light,color,hover} | violet/green/orange/teal 1/8/9 |
| Журнал и рейтинг | journal-warning, journal-future-bg, journal-no-topic-stripe, ranking-fallback, schedule-empty-tone/hover | orange-7, ссылки на surface-2, gray-7/0 без темы; цвет предмета приоритетен |
| Мосты | color-primary, color-primary-hover | наследуют accent/accent-600 |

Составные backdrop, topbar-bg, font и mono также остаются в SCSS.
Новые семантические токены добавлять только при наличии потребителей.

## Прямые привязки вне общего словаря

| Источник | Назначение | Решение |
|---|---|---|
| src/scss/shared/_tokens.scss, _mantine.scss | 14 оригинальных шкал Mantine 0–9, white/black, fs-ok/danger/warning и базовые шкалы Sass | Не переопределять глобальную палитру. Семантические токены ссылаются на её известные значения; новые семантические токены добавлять поверх неё. |
| src/scss/admin/_variables.scss, _wp-bridge.scss | Нативная цветовая тема WP, поля/редакторы admin, WP bridge | Отдельная тема от Manage/Learn; стандартный WP UI остаётся прежним. |
| src/scss/shared/_bundle-colors.scss, _chip-palette.scss, _tokens.scss (step-type-palette и soft) | Типы работ/шагов, статусы, чипы, цвета материалов | Аудит потребителей, затем отдельные ключи работ/бейджей. Не заменять глобальный Sass-цвет, если его используют публичные/админские экраны. |
| src/scss/player/_variables.scss, components/_types.scss, src/js/player/icons.js | Цвета типов лекция/видео/занятие/задача/практика/СР/ДЗ/опрос/экзамен; прямые зеркала #1c7ed6, #495057, #f03e3e, #868e96, #099268, #7048e8, #e8590c, #0c8599, #e03131 и мягкие фоны | Отдельный этап: единые runtime-токены по типу, заменить JS-зеркало без изменения дефолта. |
| src/scss/player/components/_step-work.scss | Работы: --work-light/color/hover (семейство 1/8/9), фон модалки, тень успеха | Семантические ключи работы; прозрачные слои выделить отдельно, сохранить исходные RGB. |
| src/scss/profile/components/_dashboard.scss | Полоса экзамена с белой диагональю, плитки оттенков 0/1/9, расписание gray-7/0 без темы | Цвет предмета из SubjectColor/swatches, не общий override. Семантические правила оттенков и нейтральное состояние; не менять белую диагональ и интерактивный hover. |
| src/scss/profile/components/_journal.scss | orange-7 для предупреждения, состояния журнала | Отдельный семантический ключ. Сохранить штриховку без темы и будущую серую ячейку с темой. |
| src/scss/player/components/_step-video.scss, _shell.scss, src/scss/assessment/components/_hybrid.scss | Полупрозрачные белые/тёмные оверлеи, тени, видеоконтролы | При необходимости выделить семантические цвет/прозрачность в SCSS, проверить контраст. |
| src/scss/kege/_variables.scss, components/_base.scss, _entry.scss | Собственные kege-navy/cyan/teal/red/green, поверхности, таймер, текст, навигация, таблицы и тени | Исключено: независимое оформление станции КЕГЭ; не менять. |
| src/scss/profile/_variables.scss, shared/_tokens.scss | Высоты профиля 34px, обычного селекта 42px, компактного 34px, размеры таблиц, spacing, шрифты; брейкпоинты/размеры печати | Геометрию UI вводить точечно через общие CSS-токены после аудита; не изменять технические размеры и брейкпоинты. |
| src/scss/common/components/* | Общие toggle, confirm, tooltip, split button, поля | В кабинете наследуют bridge --color-primary; в admin — WP bridge. Остальные Sass-цвета проверить отдельно, не менять общую админку. |
| inc/Enums/Ui/Icon.php, src/js/common/icons.js, SVG/изображения | Иконки currentColor, фирменные изображения и отдельные фиксированные иллюстрации | UI-иконки наследуют семантические токены, брендинг не перекрашивать. |
| inc/Services/Task/ConditionHtmlNormalizer.php, содержимое уроков/ответов, публичные стили/виджеты | Авторский контент, таблицы и цвета материалов | Не заменять цвет авторского содержимого; оболочка контента может использовать surface/ink только там, где уже наследует их. |

Эта карта фиксирует первый срез; полный поэлементный аудит цветов работ, рейтинга,
бейджей, составных градиентов, внешних SVG и геометрии ещё не закрыт.

## Дальнейший аудит

Не переносить настройки общей темы в WordPress. При миграции экранов менять
только семантические привязки компонентов к общему словарю; сравнивать
исходные цвета, геометрию и состояния. Стандартные высоты 34/42 px и выбор
цветов предметов через Mantine остаются независимыми.
