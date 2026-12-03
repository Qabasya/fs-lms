const students = [
  ['Андреева Мария Олеговна', 'Математика', 'М-11А', 'Пн, Чт · 16:30', '24/101'],
  ['Белов Артём Сергеевич', 'Информатика', 'И-10Б', 'Вт, Пт · 17:00', '24/102'],
  ['Волкова Алиса Игоревна', 'Русский язык', 'Р-11А', 'Ср · 15:30', '24/103'],
  ['Громов Иван Петрович', 'Математика', 'М-11А', 'Пн, Чт · 16:30', '24/104'],
  ['Данилова Софья Андреевна', 'Информатика', 'И-10Б', 'Вт, Пт · 17:00', '24/105'],
];
const commands = ['Просмотр', 'Экспорт', 'Перевести', 'Отчислить'];
const $ = selector => document.querySelector(selector);
const body = $('tbody');
const selected = new Set();
let active;

function button(text, onClick) {
  const element = document.createElement('button');
  element.type = 'button';
  element.textContent = text;
  element.addEventListener('click', onClick);
  return element;
}

function position() {
  if (!active?.popup.matches(':popover-open')) return;
  const {popup, trigger} = active;
  const rect = trigger.getBoundingClientRect();
  const top = rect.bottom + 4 + popup.offsetHeight <= innerHeight
    ? rect.bottom + 4 : Math.max(0, rect.top - popup.offsetHeight - 4);
  popup.style.top = top + 'px';
  popup.style.left = Math.max(0, Math.min(innerWidth, rect.right) - popup.offsetWidth) + 'px';
}

function render() {
  active = undefined;
  body.replaceChildren();
  $('#status').textContent = '';
  const variant = $('input[name=variant]:checked').value;
  const visible = students.filter(([name, subject, group]) =>
    name.toLowerCase().includes($('#search').value.toLowerCase().trim()) &&
    (!$('#subject').value || $('#subject').value === subject) &&
    (!$('#group').value || $('#group').value === group));
  $('#count').textContent = visible.length;
  function syncSelection() {
    const count = visible.filter(([name]) => selected.has(name)).length;
    $('#all').checked = count > 0 && count === visible.length;
    $('#all').indeterminate = count > 0 && count < visible.length;
  }
  $('#all').onchange = () => {
    visible.forEach(([name]) => $('#all').checked ? selected.add(name) : selected.delete(name));
    render();
  };
  syncSelection();
  for (const student of visible) {
    const [name] = student;
    const row = body.insertRow();
    const check = document.createElement('input');
    check.type = 'checkbox';
    check.checked = selected.has(name);
    check.setAttribute('aria-label', 'Выбрать: ' + name);
    check.onchange = () => {
      if (check.checked) selected.add(name);
      else selected.delete(name);
      syncSelection();
    };
    row.insertCell().append(check);
    const cells = student.map(value => {
      const cell = row.insertCell();
      cell.textContent = value;
      return cell;
    });
    const actions = document.createElement('div');
    actions.className = 'actions ' + variant;
    const cell = row.insertCell();
    cell.append(actions);
    const popup = document.createElement('div');
    popup.popover = 'auto';
    popup.id = 'commands-' + students.indexOf(student);
    cell.append(popup);
    function choose(command) {
      popup.hidePopover();
      $('#status').textContent = 'Мокап · ' + command + ' — ' + name;
    }
    if (variant !== 'menu') {
      const view = button(variant === 'name' ? name : commands[0], () => choose(commands[0]));
      if (variant === 'name') {
        view.className = 'name';
        cells[0].replaceChildren(view);
      } else {
        actions.append(view);
      }
    }
    const label = {outline: '⌄', text: '…', menu: 'Действия ⌄', name: '…'}[variant];
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.textContent = label;
    trigger.className = 'more';
    trigger.popoverTargetElement = popup;
    trigger.setAttribute('aria-label', 'Действия — ' + name);
    actions.append(trigger);
    for (const command of variant === 'menu' ? commands : commands.slice(1)) {
      popup.append(button(command, () => choose(command)));
    }
    popup.addEventListener('toggle', () => {
      if (popup.matches(':popover-open')) {
        active = {popup, trigger};
        position();
      }
    });
  }
}

for (const [selector, index] of [['#subject', 1], ['#group', 2]]) {
  for (const value of new Set(students.map(student => student[index]))) {
    $(selector).add(new Option(value, value));
  }
}
document.querySelectorAll('fieldset input, select').forEach(input => input.addEventListener('change', render));
$('#search').addEventListener('input', render);
window.addEventListener('resize', position);
document.addEventListener('scroll', position, true);
render();
