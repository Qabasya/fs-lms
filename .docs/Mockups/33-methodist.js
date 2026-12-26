(() => {
  const $ = id => document.getElementById(id);
  const esc = value => String(value ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
  const btn = (action, text, cls = '', i = '', title = '') =>
    '<button type="button" class="'+cls+'" data-a="'+action+'" data-i="'+i+'"'+
    (title ? ' title="'+title+'" aria-label="'+title+'"' : '')+'>'+text+'</button>';
  const field = (key, label, value, rows = 0) => '<label>'+label+
    (rows ? '<textarea id="'+key+'" rows="'+rows+'">'+esc(value)+'</textarea>' :
      '<input id="'+key+'" value="'+esc(value)+'">')+'</label>';
  const select = (key, label, items, value) => '<label>'+label+'<select id="'+key+'">'+
    items.map(x => '<option'+(x === value ? ' selected' : '')+'>'+x+'</option>').join('')+'</select></label>';
  const types = ['Практика','Домашняя работа','Самостоятельная работа','Опрос'];
  const tasks = [
    ['Пары с чётной суммой','Дана последовательность 3, 5, 6, 8, 1, 7. Сколько пар соседних элементов имеют чётную сумму?', '3'],
    ['Максимальная сумма пары','Найдите максимальную сумму двух соседних чисел в последовательности 12, 4, 17, 8, 3.', '25'],
    ['Тройки чисел','Сколько троек соседних элементов последовательности 1, 2, 3, 5, 4, 6 имеют сумму больше 10?', '2'],
    ['Кратность семи','Сколько чисел от 1 до 100 включительно делятся на 7?', '14']
  ].map(([name, body, answer], i) => ({name,body,answer,id:17001+i,points:1}));
  const work = (name = '', items = [], type = types[0]) => ({name, items:structuredClone(items), type, kind:'work'});
  const bank = [work('№17 · Обработка последовательностей', tasks.slice(1)),work('Делимость чисел', tasks.slice(3), types[1]),work('Пары и тройки',tasks.slice(0,3))];
  const lesson = name => ({name, steps:[{kind:'text',name:'Теория',body:''},{kind:'video',name:'Видео',body:''},work(),work('',[],types[1])]});
  const group = (name, names = []) => ({name, lessons:names.map(lesson)});
  const courses = [
    {name:'Информатика ЕГЭ', modules:[
      group('Основы Python',['Переменные и типы','Условия и циклы']),
      group('Обработка данных',['Чтение из файла','Перебор соседних пар','Обработка троек','Срезы и функция zip']),
      group('Алгоритмы',['Двоичный поиск','Сортировки'])
    ]},
    {name:'Информатика ОГЭ', modules:[group('Алгоритмизация',['Исполнитель Робот','Циклы'])]},
    {name:'Python с нуля', modules:[group('Первые шаги',['Ввод и вывод данных'])]}
  ];
  const demo = courses[0].modules[1].lessons[1];
  demo.steps[0].body = 'Соседние элементы списка можно перебрать с помощью zip(a, a[1:]). Каждая пара состоит из текущего и следующего элемента.';
  demo.steps[2] = work('№17 · Пары чисел',tasks.slice(0,2));
  let ci=0, mi=1, li=1, si=13, folded=false, timer;
  const panel = $('panel');
  const course = () => courses[ci];
  const moduleAt = () => course().modules[mi];
  const current = () => moduleAt()?.lessons[li];
  const step = () => current()?.steps[si];
  function notify(message) {
    clearTimeout(timer);
    $('notice').textContent = message;
    timer = setTimeout(() => $('notice').textContent='',2400);
  }
  const subjects=['Информатика ЕГЭ','Информатика ОГЭ','Программирование'];
  const labels={text:'Лекция',video:'Видео',work:'Работа',exam:'Экзамен'};
  const names=['Чтение последовательности','Границы цикла','Индексация','Срезы','Соседние элементы','Функция zip','Разбор примера','Условия отбора','Подсчёт пар','Поиск максимума','Проверка результата'];
  demo.steps.splice(2,0,...names.map((name,i)=>({kind:'text',name,body:[
    'Считайте числа из файла по одному числу в строке.','Чтобы обратиться к a[i+1], остановите цикл за один элемент до конца списка.',
    'Нумерация элементов списка начинается с нуля.','Срез a[1:] содержит все элементы, кроме первого.',
    'Для списка [3, 5, 6] получаются пары (3, 5) и (5, 6).','zip(a, a[1:]) соединяет каждый элемент со следующим.',
    'В паре (3, 5) сумма равна 8. Оба элемента нечётные.','Для проверки чётности используйте (x + y) % 2 == 0.',
    'Увеличивайте счётчик только для пар, прошедших проверку.','Сравнивайте текущую сумму с максимальной среди уже отобранных пар.',
    'Проверьте случай, когда ни одна пара не подходит.'
  ][i]})));
  courses.forEach((c,i)=>c.subject=subjects[i]);
  let compact=false, dirty=false;
  const tip=(a,text,cls,i,label)=>btn(a,text,cls,i,esc(label));
  function stepLabel(x,i) {
    const type=x.type||labels[x.kind];
    return (i+1)+'. '+type+(x.name && x.name!==type?' · '+x.name:'');
  }
  function draw() {
    const c=course(), l=current(), s=step();
    $('area').classList.toggle('compact',compact);
    $('courses').innerHTML = btn('fold',stepIcon('text',18,true)+'Конструктор курсов<span>'+(folded?'›':'⌄')+'</span>','folder')+
      (folded?'':'<div class="branch">'+courses.map((x,i)=>btn('course','<span class="dot"></span>'+esc(x.name),ci===i?'selected':'',i)).join('')+
      btn('newCourse','+ Создать курс','link')+'</div>');
    $('bar').innerHTML = btn('menu','☰','mobile','','Меню')+(c.cover?'<img class="cover" alt="" src="'+esc(c.cover)+'">':'')+
      '<div class="grow"><small>'+esc(c.subject)+' · '+esc(c.author||'Анна Смирнова')+'</small><h1>'+esc(c.name)+'</h1></div>'+
      '<span class="badge '+(c.published?'green':'')+'">'+(c.published?'Опубликован':'Черновик')+'</span>'+
      btn('settings','Настройка курса','secondary')+btn('preview','Просмотр','secondary')+btn('save',dirty?'Сохранить *':'Сохранить','primary');
    $('outline').innerHTML = '<div class="top"><div><h3>Структура курса</h3><small>Модулей '+c.modules.length+' · Уроков '+c.modules.reduce((n,m)=>n+m.lessons.length,0)+'</small></div>'+
      btn('compact',compact?'»':'«','collapseBtn','',''+(compact?'Развернуть структуру':'Свернуть структуру'))+btn('tree','⌄','mobile','','Показать или скрыть уроки')+'</div><div class="tree">'+
      c.modules.map((m,i)=>(m.section && m.section!==c.modules[i-1]?.section?'<small class="sectionName">'+esc(m.section)+'</small>':'')+
      tip('module','<strong>'+(i+1)+'</strong><span>'+esc(m.name)+'</span><span class="push">'+(m.closed?'›':'⌄')+'</span>','module',i,m.name)+
      (m.closed?'':m.lessons.map((lesson,j)=>tip('lesson','<span>'+(i+1)+'.'+(j+1)+'</span><b>'+esc(lesson.name)+'</b><small class="push">'+lesson.steps.length+'</small>','lesson '+(mi===i && li===j?'selected':''),i+'-'+j,lesson.name)).join('')+
      '<div class="moduleTools">'+btn('newLesson','+ Урок','link',i)+btn('library','Из банка','link',i)+btn('moduleSettings','•••','push',i,'Настроить модуль')+'</div>')).join('')+
      '</div><div class="foot">'+btn('newModule','+<span> Добавить модуль</span>','link','','Добавить модуль')+'</div>';
    $('editor').innerHTML = !l ? '<h2>Добавьте первый урок</h2><div class="actions">'+btn('newLesson','+ Создать урок','link',mi)+btn('library','Выбрать из банка','secondary',mi)+'</div>' :
      '<small>Модуль '+(mi+1)+' · '+esc(moduleAt().name)+' / Урок '+(mi+1)+'.'+(li+1)+'</small><div class="line"><h2>'+esc(l.name)+'</h2>'+
      btn('lessonSettings',l.published?'Опубликован':'Черновик','badge '+(l.published?'green':''),'','Статус урока')+btn('lessonSettings','•••','iconbtn','','Настроить урок')+'</div>'+
      '<div class="steps">'+l.steps.map((x,i)=>tip('step','<span>'+(i+1)+'</span>'+stepIcon(x.kind,19,i===si),i===si?'current':'',i,stepLabel(x,i))).join('')+
      btn('newStep','+','plus','','Добавить шаг')+'</div>'+
      (!s?btn('newStep','Добавить первый шаг','link'):'<div class="line stepHead"><b class="grow">Шаг '+esc(stepLabel(s,si))+'</b>'+
      (si?btn('prev','←','iconbtn','','Переместить влево'):'')+(si<l.steps.length-1?btn('next','→','iconbtn','','Переместить вправо'):'')+
      btn('removeStep','×','iconbtn danger','','Убрать шаг')+'</div>'+
      (s.kind==='work'?renderWork(s):field('stepTitle','Название шага',s.name)+
      (s.kind==='exam'?select('content','Контрольная или экзамен',['Выберите работу','Диагностика · Вариант 1','Пробный ЕГЭ'],s.body):
      field('content',s.kind==='text'?'Текст лекции':'Ссылка на видео',s.body,s.kind==='text'?12:0)+
      '<label>Материалы<input id="files" type="file" multiple></label><small id="fileList">'+esc(s.files?.join(', '))+'</small>')));
  }
  function renderWork(s) {
    return '<div class="step"><span class="tile">'+stepIcon('work',20,true)+'</span><div class="grow"><b>Работа</b><small>Соберите здесь или выберите готовую</small></div>'+
      btn('works','Выбрать из банка','secondary')+'</div><div class="split">'+field('name','Название работы',s.name)+select('type','Тип работы',types,s.type)+'</div>'+
      '<details><summary>Настройки работы</summary><div class="split">'+field('prefix','Префикс нумерации',s.prefix)+'<label>Попытки (0 — без ограничений)<input id="attempts" type="number" min="0" value="'+(s.attempts||0)+'"></label></div></details>'+
      '<div class="line"><h3>Задания · '+s.items.length+'</h3><small class="push">Баллы за работу · '+s.items.reduce((n,x)=>n+x.points,0)+'</small></div>'+
      '<div class="tasklist">'+(s.items.map((x,i)=>'<div class="taskrow"><span class="num">'+(i+1)+'</span><span class="tile">'+stepIcon('text',17,true)+'</span>'+
      btn('edit','<b>'+esc(x.name)+'</b><small>'+(x.id?'№'+x.id:'Новое')+' · '+esc(x.template||'Текст')+' · '+x.points+' б.</small>','grow',i)+
      (i?btn('up','↑','iconbtn',i,'Выше'):'')+(i<s.items.length-1?btn('down','↓','iconbtn',i,'Ниже'):'')+
      btn('swap','⇄','iconbtn',i,'Заменить из банка')+btn('edit','✎','iconbtn',i,'Изменить задание')+btn('remove','×','iconbtn danger',i,'Убрать из работы')+'</div>').join('')||
      '<p class="empty">Добавьте первое задание</p>')+'</div><div class="actions">'+btn('add','+ Создать задание','primary')+btn('tasks','Из банка заданий','secondary')+'</div>';
  }
  function drawer(title, content, action='', submit='Готово') {
    panel.classList.remove('wide');
    panel.setAttribute('aria-label',title);
    panel.innerHTML='<div class="top"><div class="grow"><small>'+esc(course().name)+'</small><h2>'+esc(title)+'</h2></div>'+
      btn('wide','⛶','iconbtn','','Изменить ширину')+btn('close','×','iconbtn','','Закрыть')+'</div><div class="inside"><div>'+content+'</div></div>'+
      '<div class="foot">'+btn('close',action?'Отмена':'Закрыть','secondary')+(action?btn(action,submit,'primary'):'')+'</div>';
    if(!panel.open) panel.showModal();
    panel.querySelector('input')?.focus();
  }
  let cover, replaceIndex=-1;
  function settings(fresh) {
    const c=fresh?{}:course();
    cover=c.cover;
    drawer(fresh?'Создать курс':'Настройка курса',
      field('courseTitle','Название курса',c.name)+select('subject','Предмет',subjects,c.subject)+
      field('author','Автор',c.author||'Анна Смирнова')+
      '<label>Обложка<input type="file" id="coverFile" accept="image/png,image/jpeg,image/webp"></label><img class="cover" id="coverPreview" alt="Обложка" '+(cover?'src="'+esc(cover)+'"':'hidden')+'>'+
      '<h3>Доступ</h3>'+select('access','Самостоятельное прохождение',['Выключено','Включено'],c.access)+
      '<small>Для самостоятельного прохождения подходят только задания с автоматической проверкой.</small>'+
      select('audience','Направление учеников',['Не выбрано',...subjects],c.audience)+
      select('classGroup','Назначить группе',['Без группы','КЕГЭ-1','КЕГЭ-2','КОГЭ-1'],c.classGroup)+
      (fresh?'':select('publication','Статус курса',['Черновик','Опубликован'],c.published?'Опубликован':'Черновик'))+
      '<p class="paper">Демонстрация. Изменения сохраняются только в браузере, ученики не получат доступ.</p>',
      fresh?'createCourse':'updateCourse',fresh?'Создать курс':'Сохранить настройки');
  }
  function persist() {
    try {
      localStorage.setItem('fs-demo-33-v2',JSON.stringify({courses,ci,mi,li,si,compact}));
      dirty=false; notify('Сохранено в этом браузере');
    } catch { notify('Не удалось сохранить. Проверьте размер обложки и доступ к хранилищу.'); }
  }
  function move(list,index,to) {
    list.splice(to,0,list.splice(index,1)[0]);
  }
  const positions=list=>list.map((_,i)=>String(i+1));
  function warn(text) {
    let box=$('warning');
    if(!box) {
      box=document.createElement('small'); box.id='warning';
      panel.querySelector('.foot').prepend(box);
    }
    box.textContent=text;
  }
  const library=courses.map(c=>({name:c.modules[0].lessons[0].name,subject:c.subject,lesson:structuredClone(c.modules[0].lessons[0])}));
  library[0].lesson.steps=[{kind:'text',name:'Переменные',body:'Переменная хранит значение. Например, x = 5.'}];
  library[1].lesson.steps=[{kind:'text',name:'Робот',body:'Составьте маршрут Робота до правой границы поля.'}];
  library[2].lesson.steps=[{kind:'text',name:'Ввод',body:'Функция input() читает строку.'}];
  function filterBank() {
    const rows=Array.from(panel.querySelectorAll('.choice'));
    rows.forEach(row=>row.hidden=(!row.textContent.toLowerCase().includes($('search').value.trim().toLowerCase()) ||
      ($('filter').selectedIndex && row.dataset.subject!==$('filter').value)));
    $('none').hidden=rows.some(row=>!row.hidden);
  }
  function showBank(kind) {
    const works=kind==='works', lessons=kind==='library';
    drawer(works?'Банк работ':lessons?'Банк уроков':'Банк заданий',
      '<div class="split">'+field('search','Поиск по названию или номеру','')+select('filter','Предмет',['Все предметы',...subjects])+'</div>'+
      (works?'<small>Копия заменит работу на этом шаге. Оригинал останется в банке.</small>':'')+
      (works?bank:lessons?library:tasks).map((x,i)=>'<div class="choice" data-subject="'+esc(x.subject||subjects[0])+'"><div class="grow"><small>'+esc(x.subject||subjects[0])+'</small><b>'+esc(x.name)+'</b><p>'+
      (works?x.items.map(t=>esc(t.name)).join(' · '):lessons?esc(x.lesson.steps[0].body):'№'+x.id+' · '+esc(x.body))+'</p></div>'+
      (works?btn('pickWork','Выбрать','secondary',i):lessons?btn('pickLesson','Добавить копию','secondary',i):btn('pickTask','Добавить копию и изменить','secondary',i))+'</div>').join('')+
      '<p id="none" hidden>Ничего не найдено</p>');
  }
  let editIndex, target, pendingWork, source;
  function editTask(i,copy) {
    editIndex=i;
    const t=copy||step().items[i]||{};
    source=copy?.id||t.source;
    drawer(copy?'Копия задания №'+source:i<0?'Новое задание':'Редактирование задания',
      '<small>'+esc(current().name)+' / '+esc(step().name || step().type)+'</small>'+
      '<div class="split">'+field('taskTitle','Название задания',t.name)+select('template','Тип шаблона',['Текст','Задание с кодом'],t.template)+'</div>'+
      field('body','Условие',t.body,7)+
      '<div class="split">'+field('answer','Правильный ответ',t.answer)+
      '<label>Баллы<input type="number" min="1" required id="points" value="'+(t.points||1)+'"></label></div>'+
      '<div id="listing" '+(t.template==='Задание с кодом'?'':'hidden')+'>'+field('code','Листинг кода (Python)',t.code,5)+'</div>'+
      field('solution','Решение для ученика (необязательно)',t.solution,4)+
      '<details><summary>Тематика, источник и файлы</summary><div class="split">'+field('topic','Тематика',t.topic)+field('origin','Источник',t.origin||(source?'Тренажёр №'+source:''))+'</div>'+
      '<label>Файлы задания<input type="file" id="taskFiles" multiple></label><small>'+esc(t.files?.join(', '))+'</small></details>'+
      btn('check','Как увидит ученик','secondary')+'<div id="sample" class="paper" hidden></div>',
      'apply',i<0?'Добавить в работу':'Сохранить задание');
  }
  function valid(...keys) {
    for(const key of keys) {
      const input=$(key);
      input.setCustomValidity(input.value.trim()?'':'Заполните поле');
      if(!input.reportValidity()) return false;
    }
    return true;
  }
  function switchLesson(m,l) {
    mi=m; li=l; si=0; moduleAt().closed=false;
    $('outline').classList.remove('expanded');
    $('editor').scrollTop=0;
  }
  function preview() {
    drawer('Просмотр урока',current()?'<h2>'+esc(current().name)+'</h2>'+current().steps.map(s=>
      s.kind==='work'?(s.items.length?'<h3>'+esc(s.name||s.type)+'</h3>'+s.items.map((t,i)=>'<div class="paper">'+esc(s.prefix)+(i+1)+'. '+esc(t.body)+'</div><input aria-label="Ваш ответ" placeholder="Ваш ответ">').join(''):''):
      s.body?'<h3>'+esc(s.name)+'</h3><div class="paper">'+esc(s.body)+'</div>':'').join(''):'Добавьте урок в структуру курса.');
  }
  document.addEventListener('input',e=>{
    const el=e.target;
    if(el.id==='search'||el.id==='filter') filterBank();
    if(el.id==='template') $('listing').hidden=!el.selectedIndex;
    if(el.id==='coverFile' && el.files.length) {
      const reader=new FileReader();
      reader.onload=()=>{cover=reader.result; $('coverPreview').src=cover; $('coverPreview').hidden=false;};
      reader.readAsDataURL(el.files[0]);
    }
    if(['content','type','name','stepTitle','prefix','attempts','files'].includes(el.id)) {
      const key=({content:'body',stepTitle:'name'})[el.id]||el.id;
      step()[key]=el.id==='files'?Array.from(el.files,f=>f.name):el.id==='attempts'?Math.max(0,Math.floor(+el.value)):el.value;
      dirty=true;
      $('bar').querySelector('.primary').textContent='Сохранить *';
      if(el.id==='type'||el.id==='files') draw();
      else {
        const label=stepLabel(step(),si), active=$('editor').querySelector('.current');
        active.title=label; active.setAttribute('aria-label',label);
        $('editor').querySelector('.stepHead b').textContent='Шаг '+label;
      }
    }
    if($('sample')) $('sample').hidden=true;
  });
  document.addEventListener('click',e=>{
    const b=e.target.closest('[data-a]');
    if(!b) return;
    const a=b.dataset.a, i=Number(b.dataset.i), s=step();
    switch(a) {
      case 'menu': document.body.classList.toggle('menu'); return;
      case 'tree': $('outline').classList.toggle('expanded'); return;
      case 'fold': folded=!folded; break;
      case 'course': ci=i; switchLesson(0,0); document.body.classList.remove('menu'); break;
      case 'module': course().modules[i].closed=!course().modules[i].closed; break;
      case 'lesson': switchLesson(...b.dataset.i.split('-').map(Number)); break;
      case 'step': si=i; break;
      case 'compact':
        compact=!compact;
        try { localStorage.setItem('fs-demo-33-compact',String(compact)); } catch { /* Режим останется до перезагрузки. */ }
        break;
      case 'settings': settings(false); return;
      case 'newCourse': settings(true); return;
      case 'createCourse': case 'updateCourse': {
        if(!valid('courseTitle','author')) return;
        const fresh=a==='createCourse', published=!fresh && !!$('publication').selectedIndex;
        if($('access').selectedIndex && !$('audience').selectedIndex) return warn('Выберите направление для самостоятельного прохождения.');
        if(published && !course().modules.some(m=>m.lessons.some(l=>l.published))) return warn('Сначала опубликуйте урок через меню «•••».');
        if(fresh) {
          ci=courses.push({modules:[group('Первый модуль')]})-1; switchLesson(0,0);
          document.body.classList.remove('menu');
        }
        Object.assign(course(),{name:$('courseTitle').value.trim(),subject:$('subject').value,author:$('author').value,cover,published,
          access:$('access').value,audience:$('audience').value,classGroup:$('classGroup').value});
        persist(); break;
      }
      case 'library': target=i; showBank('library'); return;
      case 'pickLesson': switchLesson(target,course().modules[target].lessons.push(structuredClone(library[i].lesson))-1); break;
      case 'moduleSettings': case 'newModule': {
        target=a==='newModule'?-1:i;
        const m=course().modules[target]||{};
        drawer(target<0?'Новый модуль':'Настройка модуля',field('modName','Название модуля',m.name)+
          field('section','Раздел (необязательно)',m.section)+field('description','Описание',m.description,3)+
          select('extra','Расположение',['Основная программа','Дополнительные темы'],m.extra?'Дополнительные темы':'Основная программа')+
          (target<0?'':select('position','Позиция',positions(course().modules),String(i+1))),'saveModule',target<0?'Создать':'Применить'); return;
      }
      case 'saveModule': {
        if(!valid('modName')) return;
        const list=course().modules, m=list[target]||group(''), active=target<0?m:moduleAt();
        Object.assign(m,{name:$('modName').value,section:$('section').value,description:$('description').value,extra:!!$('extra').selectedIndex});
        if(target<0) list.push(m); else move(list,target,$('position').selectedIndex);
        list.sort((a,b)=>Number(!!a.extra)-Number(!!b.extra));
        mi=list.indexOf(active);
        if(target<0) switchLesson(mi,0);
        break;
      }
      case 'lessonSettings':
        drawer('Настройка урока',field('lessonName','Название урока',current().name)+
          select('lessonPosition','Позиция в модуле',positions(moduleAt().lessons),String(li+1))+
          select('lessonState','Статус урока',['Черновик','Опубликован'],current().published?'Опубликован':'Черновик')+
          btn('removeLesson','Убрать урок из модуля','danger'),'saveLesson','Применить'); return;
      case 'saveLesson': {
        if(!valid('lessonName')) return;
        const published=!!$('lessonState').selectedIndex;
        if(published && (!current().steps.length||current().steps.some(x=>x.kind==='work'?(!x.name.trim()||!x.items.length):(!x.body?.trim()||x.body==='Выберите работу')))) return warn('Заполните или удалите пустые шаги перед публикацией.');
        current().name=$('lessonName').value; current().published=published;
        move(moduleAt().lessons,li,$('lessonPosition').selectedIndex); li=$('lessonPosition').selectedIndex;
        break;
      }
      case 'removeLesson': drawer('Убрать урок?',esc(current().name),'confirmLesson','Убрать'); return;
      case 'confirmLesson': moduleAt().lessons.splice(li,1); switchLesson(mi,0); break;
      case 'prev': case 'next': {
        const to=si+(a==='prev'?-1:1); move(current().steps,si,to); si=to; break;
      }
      case 'removeStep': drawer('Убрать шаг?',esc(stepLabel(s,si)),'confirmStep','Убрать'); return;
      case 'confirmStep': current().steps.splice(si,1); si=Math.max(0,si-1); break;
      case 'newLesson': target=i; drawer('Новый урок',field('titleField','Название',''),'create','Создать'); return;
      case 'create':
        if(!valid('titleField')) return;
        switchLesson(target,course().modules[target].lessons.push({name:$('titleField').value.trim(),steps:[]})-1);
        break;
      case 'newStep': drawer('Добавить шаг',select('kind','Тип шага',Object.values(labels))+field('stepName','Название',''),'insert','Добавить'); return;
      case 'insert': {
        const name=$('stepName').value.trim(), kind=Object.keys(labels)[$('kind').selectedIndex];
        si=current().steps.push(kind==='work'?work(name):{kind,name:name||$('kind').value,body:''})-1;
        break;
      }
      case 'works': showBank('works'); return;
      case 'tasks': replaceIndex=-1; showBank('tasks'); return;
      case 'pickWork':
        pendingWork=bank[i];
        if(s.items.length||s.name) {
          drawer('Заменить работу?', '<p>Вместо «'+esc(s.name||s.type)+'» на этом шаге будет копия «'+esc(pendingWork.name)+'». Текущие задания будут убраны из шага.</p>','replace','Заменить'); return;
        }
        current().steps[si]=structuredClone(pendingWork); break;
      case 'replace': current().steps[si]=structuredClone(pendingWork); break;
      case 'swap': replaceIndex=i; showBank('tasks'); return;
      case 'pickTask': editTask(replaceIndex,tasks[i]); return;
      case 'edit': editTask(i); return;
      case 'add': editTask(-1); return;
      case 'check':
        $('sample').hidden=false; $('sample').textContent=$('body').value||'Введите условие';
        $('sample').scrollIntoView({block:'nearest'}); return;
      case 'apply': {
        if(!valid('taskTitle','body','answer','points')) return;
        const t={source,template:$('template').value,code:$('template').selectedIndex?$('code').value:'',topic:$('topic').value,origin:$('origin').value,
          files:$('taskFiles').files.length?Array.from($('taskFiles').files,f=>f.name):s.items[editIndex]?.files,name:$('taskTitle').value.trim(),body:$('body').value,points:Number($('points').value),answer:$('answer').value,solution:$('solution').value};
        if(editIndex<0) s.items.push(t); else s.items[editIndex]=t;
        break;
      }
      case 'remove': s.items.splice(i,1); break;
      case 'up': case 'down': s.items.splice(i+(a==='up'?-1:1),0,s.items.splice(i,1)[0]); break;
      case 'preview': preview(); return;
      case 'save': persist(); break;
      case 'wide': panel.classList.toggle('wide'); return;
      case 'close': panel.close(); return;
    }
    if(!['save','updateCourse','createCourse','compact','fold','course','lesson','module','step'].includes(a)) dirty=true;
    if(panel.open) panel.close();
    draw();
    if(['apply','pickTask'].includes(a)) $('editor').querySelector('.taskrow:last-child')?.scrollIntoView({block:'nearest'});
  });
  try {
    compact=localStorage.getItem('fs-demo-33-compact')==='true';
    const saved=JSON.parse(localStorage.getItem('fs-demo-33-v2'));
    if(saved?.courses?.length) {
      courses.splice(0,courses.length,...saved.courses);
      ({ci,mi,li,si}=saved);
    }
  } catch { /* Локальное хранение для file:// может быть отключено. */ }
  const bubble=document.createElement('div');
  bubble.className='stepTip'; bubble.hidden=true; document.body.append(bubble);
  function showTip(e) {
    const b=e.target.closest('.steps button,.compact .tree button[aria-label]');
    if(!b) return;
    b.removeAttribute('title');
    const rect=b.getBoundingClientRect();
    bubble.textContent=b.getAttribute('aria-label');
    bubble.hidden=false;
    const left=Math.max(6,Math.min(innerWidth-bubble.offsetWidth-6,rect.x+rect.width/2-bubble.offsetWidth/2));
    bubble.style.left=left+'px';
    bubble.style.top=(rect.top>bubble.offsetHeight+10?rect.top-bubble.offsetHeight-6:rect.bottom+6)+'px';
  }
  for(const name of ['pointerover','focusin']) document.addEventListener(name,showTip);
  for(const name of ['pointerout','focusout','click','scroll','keydown']) document.addEventListener(name,()=>bubble.hidden=true,true);
  draw();
})();
