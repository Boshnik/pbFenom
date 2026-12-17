Расширение pbFenom
================

# Добавление тегов

В шаблонизаторе принято различать два типа тегов: _компиляторы_ и _функции_.
Компиляторы вызываются во время преобразования кода шаблона в PHP код и возвращают PHP код который будет вставлен вместо тега.
А функции вызываются непременно в момент выполнения шаблона и возвращают непосредственно данные которые будут отображены.
Среди тегов как и в HTML есть строчные и блоковые теги.

## Линейные функции

```php
$fenom->addFunction(string $name, callable $callback [, callable $parser]);
```

Колбэк получает аргументы тега массивом вместе с контекстом рендера:

```php
$fenom->addFunction('greet', function (array $params, pbFenom\Render $tpl) {
    return 'Привет, ' . ($params['name'] ?? $params[0] ?? 'мир');
});
```
```smarty
{greet name="Мир"}
{greet "Мир"}
```

Это давний контракт. Фреймворки поверх pbFenom пробрасывают в `addFunction()`
пользовательские колбэки как есть, поэтому он намеренно оставлен без изменений.

### Раскладка на сигнатуру колбэка

`addFunctionSmart()` сопоставляет аргументы тега с параметрами колбэка через рефлексию:
именованные — по имени, остальные — по позиции.

```php
$fenom->addFunctionSmart('greet', function (string $name, string $greeting = 'Привет'): string {
    return "$greeting, $name!";
});
```
```smarty
{greet name="Мир"}                       {* Привет, Мир! *}
{greet name="Мир" greeting="Здравствуй"} {* Здравствуй, Мир! *}
{greet "Мир"}                            {* позиционно *}
```

Имена параметров становятся частью API шаблона: переименование ломает шаблоны, а у
нативной функции всплывает родное PHP-именование (`strtoupper` принимает `$string`).
Пропущенный обязательный аргумент сообщается на этапе компиляции.

Параметр, допускающий `null` и не имеющий значения по умолчанию, получает `null`, если тег
его не передал (`function (?string $a, string $b)` и `{f b="ok"}` — это `f(null, "ok")`).
Вариативный параметр забирает все оставшиеся позиционные аргументы или ни одного: для
`function (string $a, string ...$rest)` `{v "x" "y" "z"}` — это `v("x", "y", "z")`, а
`{v a="x"}` — `v("x")`. Позиционный аргумент попадает в параметр со своим номером, даже
если предыдущий параметр передан по имени.

Принимается любой callable — замыкание, массив, объект с `__invoke`, строка
`Class::method`, имя функции. Замыкание нельзя вписать в скомпилированный шаблон,
поэтому оно достаётся через реестр в рантайме; строковый callable чуть быстрее.

### Собственный парсер

```php
$fenom->addFunction('some_function', $callback,
    function (pbFenom\Tokenizer $tokenizer, pbFenom\Tag $tag) {
        /* вернуть PHP-код тега */
    });
```

### Один колбэк, обе формы вызова

Зарегистрируйте его дважды под одним именем:

```php
$excerpt = fn(string $text, int $words = 10): string => /* ... */;
$fenom->addModifier('excerpt', $excerpt);
$fenom->addFunctionSmart('excerpt', $excerpt);
```
```smarty
{$post.body|excerpt:20}
{excerpt text=$post.body words=20}
```

Два вызова вместо одного помощника — намеренно: второй занимает имя **тега**, а имена
тегов конфликтуют. `escape` и `strip` являются одновременно встроенным модификатором и
встроенным блочным тегом, поэтому один вызов, делающий и то и другое молча, мог бы
перезаписать `{strip}...{/strip}`.

## Блоковые функции

Добавление блоковой функции аналогичен добавлению строковой за исключением того что есть возможность указать парсер для закрывающего тега.

```php
$fenom->addBlockFunction(string $function_name, callable $callback[, callable $parser_open[, callable $parser_close]]);
```

Сам коллбек принимает первым аргументом контент между открывающим и закрывающим тегом, а вторым аргументом - ассоциативный массив из аргуметов тега:
```php
$fenom->addBlockFunction('some_block_function', function (array $params, $content) { /* ... */});
```

## Линейный компилятор

Добавление строчного компилятора осуществляеться очень просто:

```php
$fenom->addCompiler(string $compiler, callable $parser);
```

Парсер должен принимать `pbFenom\Tokenizer $tokenizer`, `pbFenom\Template $template` и возвращать PHP код.
Компилятор так же можно импортировать из класса автоматически

```php
$fenom->addCompilerSmart(string $compiler, $storage);
```

`$storage` может быть как классом так и объектом. В данном случае шаблонизатор будет искать метод `tag{$compiler}`, который будет взят в качестве парсера тега.

Сгенерированный код читает и пишет переменные шаблона через массив `$var`. Внутри
`{foreach}` переменные цикла привязаны к PHP-ссылкам, поэтому код, который передаёт весь
`$var` куда-то по значению — в коллбек, в другой шаблон, — не должен писать просто `$var`:
копия массива делит элемент переменной цикла с самим циклом, и запись в вызываемом коде
изменит переменную цикла у вызывающего. Вместо этого используйте
`$tag->tpl->getVarExport()`; вне цикла он возвращает сам `$var`.

```php
$fenom->addCompiler('widget', function (pbFenom\Tokenizer $tokens, pbFenom\Tag $tag) {
    return 'echo render_widget(' . $tag->tpl->getVarExport() . ');';
});
```

## Блоковый компилятор

Добавление блочного компилятора осуществяется двумя способами. Первый

```php
$fenom->addBlockCompiler(string $compiler, array $parsers, array $tags);
```

где `$parser` ассоциативный массив `["open" => parser, "close" => parser]`, сождержащий парсер на открывающий и на закрывающий тег, а `$tags` содержит список внутренних тегов в формате `["tag_name"] => parser`, которые могут быть использованы только с этим компилятором.
Второй способ добавления парсера через импортирование из класса или объекта методов:

```php
$fenom->addBlockCompilerSmart(string $compiler, $storage, array $tags, array $floats);
```

# Добавление модификаторов

```
$fenom->addModifier(string $modifier, callable $callback);
```

* `$modifier` - название модификатора, которое будет использоваться в шаблоне
* `$callback` - функция обратного вызова, которая будет вызвана для изменения данных

Например:

```smarty
{$variable|my_modifier:$param1:$param2}
```

```php
$fenom->addModifier('my_modifier', function ($variable, $param1, $param2) {
    // ...
});
```

## Вывод, который уже разметка

Под `auto_escape` результат модификатора или функции, собирающей HTML, экранируется как
любое другое значение. Пометьте такой модификатор или функцию безопасными — и тег, который
ими заканчивается, напечатает результат как есть:

```php
$fenom->addModifier('card', fn($item) => '<b>' . htmlspecialchars($item['title']) . '</b>');
$fenom->addSafeModifiers(['card']);
$fenom->addFunction('csrf', fn() => '<input type="hidden" name="_token" value="…">');
$fenom->addSafeFunctions(['csrf']);
```

```smarty
{$item|card}            {* как есть *}
{card($item)}           {* то же самое, вызов функцией *}
{$item|card|upper}      {* экранируется: последняя операция — upper *}
{$item|card ~ '!'}      {* экранируется: последняя операция — ~ *}
{set $c = $item|card}{$c}  {* экранируется: значение прошло через переменную; пишите {raw $c} *}
{csrf}                  {* как есть; {csrf:escape} экранирует *}
```

Правило то же, что у `|escape` в конце: решается при компиляции по тому, как построено
выражение, безопасный вызов должен быть всем выражением, сама строка не проверяется. Тело
безопасной блоковой функции экранируется по правилам шаблона, а её результат печатается как
есть; обычная блоковая функция получает тело сырым и экранирует результат. Безопасный
модификатор ручается за весь свой результат: если он оборачивает аргумент в разметку,
аргумент он экранирует сам. Оба списка входят в подпись кэша компиляции, а без
`auto_escape` ничего не меняют.

## Отрисованный шаблон в переменной

Шаблон, отрисованный под `auto_escape`, даёт разметку, а код хоста часто передаёт её в
другой шаблон обычной строкой. `Render::fetch()` (а значит, `pbFenom::fetch()` и
`{$.fetch()}`) запоминает результат в `pbFenom\Markup`, и под `auto_escape` значение, равное
запомненной строке, печатается как есть:

```php
$block = $fenom->fetch('bids.tpl', $bids);            // запомнено
$fenom->display('page.tpl', ['bids_html' => $block]);  // {$bids_html} печатает блок
```

Считаются только точные байты. Склейка, `trim()`, `str_replace()` или модификатор дают новую
строку, и она экранируется снова. Хост, который склеивает отрисованные куски, помечает
результат сам:

```php
$html = '';
foreach ($items as $item) {
    $html .= $fenom->fetch('item.tpl', $item);
}
$html = \pbFenom\Markup::mark($html);   // только для помеченных кусков и литеральной разметки
```

Вывод шаблона без `auto_escape` не запоминается никогда: в нём может быть сырой ввод.
Запомненная строка печатается с кавычками текста в виде сущностей (`Markup::textQuotes()`),
поэтому равная ей строка в значении атрибута его не закроет; теги, комментарии, `<script>`
и `<style>` не трогаются. Реестр держит 8 МиБ строк и вытесняет самые старые. Без
`auto_escape` ничего не меняется.

# Расширение тестового оператора

```php
$fenom->addTest(string $name, string $code);
```
`$code` - PHP код для условия, с маркером для замены на значение или переменную. 
Например, тест на целое число `is int` можно добавить как `$fenom->addTest('int', 'is_int(%s)')`. 
В шаблоне тесты выглядит как `{$a is int}`, а после компиляции выглядит приблизительно так - `is_int($a)`.

# Расширение глобальной переменной

pbFenom обладает определенным [набором глобальных переменных](../syntax.md#Системная-переменная).
Однако их может не хватать для удобной работы и в этом случае потребуется добавить свои или переопределить/удалить существующие.
Метод `pbFenom::addAccessor(string $name, callable $parser)` позволяет добавить свой обработчик-парсер `$parser`,
который будет вызван при встрече с глобальной переменной `$name` **во время компиляции шаблона**.

```php
$fenom->addAccessor('project', function (pbFenom\Tokenizer $tokens) { /* code */ }); 
```

Указанный вторым аргументом, парсер будет вызван при встречи компилятором конструкции `$.project`.
Парсер сам должен разобрать все токены из набора токенов `$tokens` до того момента пока не посчитает что ему их хватит для
интерпретации. Возвращает парсер PHP код, который должен представлять значение восле выполенения, то есть его можно втавить в `if()`.

Через метод `pbFenom::addAccessor($name, $parser)` можно переопределить уже любую другую существующую глобальную переменную.
Метод `pbFenom::removeAccessor($name)` позволяет удалить любую определенную глобальную переменную или функцию по ее имени.

## Готовые решения

Орпеделить парсер для глобальной переменной весьма трудозатратно и требует полного понимания как работают парсеры в pbFenom.
Это не удобно. Поэтому есть несколько предзаготовленных (умных) парсеров, которые берут рутину на себя, а пользователю остается указать ключевые параметры.

Умные парсеты добавляются через метод `pbFenom::addAccessorSmart(string $name, string $accessor, string $parser)`,
где `$name` имя глобальной переменной, `$accessor` — параметр к парсеру, `$parser` — предопределенный парсер.

### Доступ к свойству

Парсер `pbFenom::ACCESSOR_PROPERTY` позволит обратится к указанному свойству шаблонизатора из шаблона.
Параметр `$accessor` выступает как **имя свойства**:

```php
    $fenom->addAccessorSmart("site", "data", pbFenom::ACCESSOR_PROPERTY);
    $fenom->data = [
        "domain" => 'example.ru',
        "support" => 'support@example.ru'
    ];
```
В шаблоне появится глобальная переменная `$.site`:
```smarty
<div class="copyright">© <a href="//{$.site.domain}">{$.site.domain}</a></div>
<div class="support">Support <a href="mailto:{$.site.support}">{$.site.support}</a></div>
```
Свойством может быть любое значение — масиив, объект и т.д.

### Доступ к методу

Парсер `pbFenom::ACCESSOR_METHOD` позволит обратится к указанному методу шаблонизатора из шаблона.
Параметр `$accessor` выступает как **имя метода**:
```php
    $fenom->addAccessorSmart("fetch", "fetch", pbFenom::ACCESSOR_METHOD);
```
В шаблоне появится глобальная функция `$.fetch`:
```smarty
{set $menu = $.fetch("site/menu.tpl")} {* $menu = $fenom->fetch("site/menu.tpl") *}
```
Шаблонизатор не проверят количество и тип параметров которые передает в метод.

### Доступ к значению

Парсер `pbFenom::ACCESSOR_VAR` позволит обратится к указанному значению из шаблона.
Параметр `$accessor` выступает как **PHP выражение**, описывающее значение:
```php
    $fenom->addAccessorSmart("storage", "App::getInstance()->storage", pbFenom::ACCESSOR_VAR);
```
В шаблоне появится глобальная переменная `$.storage`:
```smarty
{set $st = $.storage.di.stamp} {* $st = App::getInstance()->storage['di']['stamp'] *}
```

### Доступ к callable

Парсер `pbFenom::ACCESSOR_CALL` позволит вызвать указанную финкцию или метод из шаблона.
Параметр `$accessor` выступает как **PHP выражение**, описывающее название функции или метод:
```php
    $fenom->addAccessorSmart("di", "App::getInstance()->di->get", pbFenom::ACCESSOR_CALL);
```
`App::getInstance()->di->get` доллжно быть callable, то есть
```php
is_callable([App::getInstance()->di, "get"]) === true;
```
В шаблоне появится глобальная переменная `$.di`:
```smarty
{set $st = $.di("stamp")} {* $st = App::getInstance()->di->get("stamp") *}
```
Шаблонизатор не проверят количество и тип параметров которые передает в метод или функцию.

# Источники шаблонов

Шаблоны можно получать из самых разных источников.
Когда вы отображаете или вызываете шаблон, либо когда вы подключаете один шаблон к другому, вы указываете источник,
вместе с соответствующим путём и названием шаблона. Если источник явно не задан, то используется источник `pbFenom\Provider`,
который считывает шаблоны из указанной директории.

Источник шаблонов должен реализовать интерфейс `pbFenom\ProviderInterface`.
Используйте метод `$fenom->setProvider(...)`  что бы добавить источник в шаблонизатор, указав название источника и, если есть необходимость,
задать директорию кеша для шаблонов из этого источника. Рассмотрим на примере, реализуем источник шаблонов из базы данных.

Создадим источник:

```php

class DbProvider implements pbFenom\ProviderInterface {
    // ...
}

```

Добавляем источник, указав удобное имя.

```php

$provider = new DbProvider();
$fenom->setProvider("db", $provider, "/tmp/cached/db");
```

Теперь источник можно использовать.

```php
$fenom->display("db:index.tpl", $vars);
```

```smarty
{include "db:menu.tpl"}
```

# Расширение кеша (эксперементальное)

Изначально pbFenom не рассчитывался на то что кеш скомпиленых шаблонов может располагаться не на файловой системе.
Однако, в теории, есть возможность реализовать свое кеширование для скомпиленых шаблонов без переопределения шаблонизатора.
Речь идет о своем протоколе, отличным от `file://`, который [можно определить](http://php.net/manual/en/class.streamwrapper.php) в PHP.

Ваш протокол должен иметь класс реализации как указано в документации [Stream Wrapper](http://www.php.net/manual/en/class.streamwrapper.php).
Класс протокола может иметь не все указанные в документации методы. Вот список методов, необходимых шаблонизатору:

* [CacheStreamWrapper::stream_open](http://www.php.net/manual/en/streamwrapper.stream-open.php)
* [CacheStreamWrapper::stream_write](http://www.php.net/manual/en/streamwrapper.stream-write.php)
* [CacheStreamWrapper::stream_close](http://www.php.net/manual/en/streamwrapper.stream-close.php)
* [CacheStreamWrapper::rename](http://www.php.net/manual/en/streamwrapper.rename.php)

Для работы через `include`:

* [CacheStreamWrapper::stream_stat](http://www.php.net/manual/en/streamwrapper.stream-stat.php)
* [CacheStreamWrapper::stream_read](http://www.php.net/manual/en/streamwrapper.stream-read.php)
* [CacheStreamWrapper::stream_eof](http://www.php.net/manual/en/streamwrapper.stream-eof.php)

**Note**
(On 2014-05-13) Zend OpCacher кроме `file://` и `phar://` не поддерживает другие протоколы.

Пример работы кеша

```php
$this->setCacheDir("redis://hash/compiled/");
```

* `$cache = fopen("redis://hash/compiled/XnsbfeDnrd.php", "w");`
* `fwrite($cache, "... <template content> ...");`
* `fclose($cache);`
* `rename("redis://hash/compiled/XnsbfeDnrd.php", "redis://hash/compiled/main.php");`
