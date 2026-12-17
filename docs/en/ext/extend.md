Extends pbFenom
=============

*TODO*

# Add tags

В шаблонизаторе принято различать два типа тегов: _компиляторы_ и _функции_.
Compilers invokes during compilation template to PHP source and have to
Компиляторы вызываются во время преобразования кода шаблона в PHP код и возвращяю PHP код который будет вставлен вместо тега.
А функции вызываются непременно в момент выполнения шаблона и возвращают непосредственно данные которые будут отображены.
Среди тегов как и в HTML есть строчные и блоковые теги.

## Inline function

```php
$fenom->addFunction(string $name, callable $callback [, callable $parser]);
```

The callback receives the tag's arguments as an array, together with the render context:

```php
$fenom->addFunction('greet', function (array $params, pbFenom\Render $tpl) {
    return 'Hello, ' . ($params['name'] ?? $params[0] ?? 'world');
});
```
```smarty
{greet name="World"}
{greet "World"}
```

This is the long-standing contract. Frameworks built on pbFenom pass user-supplied
callbacks straight through to `addFunction()`, so it is deliberately left alone.

### Mapping onto the callback's signature

`addFunctionSmart()` matches the tag's arguments against the callback's parameters by
reflection — named arguments by name, bare ones by position:

```php
$fenom->addFunctionSmart('greet', function (string $name, string $greeting = 'Hello'): string {
    return "$greeting, $name!";
});
```
```smarty
{greet name="World"}                  {* Hello, World! *}
{greet name="World" greeting="Hi"}    {* Hi, World! *}
{greet "World"}                       {* positional *}
```

The parameter names become part of your template API: renaming one breaks templates,
and a native function exposes PHP's own naming (`strtoupper` takes `$string`). A missing
required argument is reported at compile time.

A parameter that accepts `null` and has no default gets `null` when the tag leaves it out
(`function (?string $a, string $b)` with `{f b="ok"}` is `f(null, "ok")`). A variadic
parameter takes every remaining bare argument, or none: with
`function (string $a, string ...$rest)`, `{v "x" "y" "z"}` is `v("x", "y", "z")` and
`{v a="x"}` is `v("x")`. A bare argument goes to the parameter at its position, also when
an earlier parameter is passed by name.

Any callable works — closures, array callables, invokable objects, `Class::method`
strings, plain function names. Note that a closure cannot be named in generated code, so
it is reached through the registry at runtime; a string callable is marginally faster.

### A parser of your own

For full control over how the tag is parsed:

```php
$fenom->addFunction('some_function', $callback,
    function (pbFenom\Tokenizer $tokenizer, pbFenom\Tag $tag) {
        /* return the PHP code for this tag */
    });
```

### One callable, both ways

Register it twice, under the same name:

```php
$excerpt = fn(string $text, int $words = 10): string => /* ... */;
$fenom->addModifier('excerpt', $excerpt);
$fenom->addFunctionSmart('excerpt', $excerpt);
```
```smarty
{$post.body|excerpt:20}
{excerpt text=$post.body words=20}
```

Two calls rather than one helper, deliberately: the second claims a **tag** name, and
tag names collide. `escape` and `strip` are each both a built-in modifier and a built-in
block tag, so a single call that quietly did both could overwrite `{strip}...{/strip}`.

## Block function

Добавление блоковой функции аналогичен добавлению строковой за исключением того что есть возможность указать парсер для закрывающего тега.

```php
$fenom->addBlockFunction(string $function_name, callable $callback[, callable $parser_open[, callable $parser_close]]);
```

Сам коллбек принимает первым аргументом контент между открывающим и закрывающим тегом, а вторым аргументом - ассоциативный массив из аргуметов тега:

```php
$fenom->addBlockFunction('some_block_function', function ($content, array $params) {
    /* ... */
});
```

## Inline compiler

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

The generated code reads and writes template variables through the `$var` array. Inside
`{foreach}` the loop variables are bound to PHP references, so code that hands the whole
`$var` to something else by value — a callback, another template — must not write a bare
`$var`: a copy of the array shares the loop variable's element with the loop, and a write in
the callee changes the loop variable of the caller. Use `$tag->tpl->getVarExport()` in its
place; outside a loop it returns `$var` itself.

```php
$fenom->addCompiler('widget', function (pbFenom\Tokenizer $tokens, pbFenom\Tag $tag) {
    return 'echo render_widget(' . $tag->tpl->getVarExport() . ');';
});
```

## Block compiler

Добавление блочного компилятора осуществяется двумя способами.

Первый:

```php
$fenom->addBlockCompiler(string $compiler, array $parsers, array $tags);
```
где `$parser` ассоциативный массив `["open" => parser, "close" => parser]`, сождержащий парсер на открывающий и на закрывающий тег, а `$tags` содержит список внутренних тегов в формате `["tag_name"] => parser`, которые могут быть использованы только с этим компилятором.

Второй способ добавления парсера через импортирование из класса или объекта методов:

```php
$fenom->addBlockCompilerSmart(string $compiler, $storage, array $tags, array $floats);
```

# Add modifiers

```php
$fenom->addModifier(string $modifier, callable $callback);
```

* `$modifier` - название модификатора, которое будет использоваться в шаблоне
* `$callback` - коллбек, который будет вызван для изменения данных

For example:

```smarty
{$variable|my_modifier:$param1:$param2}
```

```php
$fenom->addModifier('my_modifier', function ($variable, $param1, $param2) {
    // ...
});
```

## Output that is already markup

Under `auto_escape` the result of a modifier or a function that builds HTML is escaped like
any other value. Mark such a modifier or function as safe, and a tag that ends in it prints
the result as is:

```php
$fenom->addModifier('card', fn($item) => '<b>' . htmlspecialchars($item['title']) . '</b>');
$fenom->addSafeModifiers(['card']);
$fenom->addFunction('csrf', fn() => '<input type="hidden" name="_token" value="…">');
$fenom->addSafeFunctions(['csrf']);
```

```smarty
{$item|card}            {* printed as is *}
{card($item)}           {* the same, called as a function *}
{$item|card|upper}      {* escaped: the last operation is upper *}
{$item|card ~ '!'}      {* escaped: the last operation is ~ *}
{set $c = $item|card}{$c}  {* escaped: the value went through a variable; write {raw $c} *}
{csrf}                  {* printed as is; {csrf:escape} escapes it *}
```

The rule is the one of a trailing `|escape`: decided at compile time from how the
expression is built, the safe call has to be the whole expression, the string is never
inspected. The body of a safe block function keeps the template's escaping and its result
is printed as is, while an ordinary block function gets its body raw and has its result
escaped. A safe modifier vouches for its whole result: one that wraps its argument in
markup has to escape the argument itself. Both lists are part of the compile-cache
signature, and without `auto_escape` they change nothing.

## Rendered templates in variables

A template rendered under `auto_escape` produces markup, and host code often passes it to
another template as a plain string. `Render::fetch()` (and so `pbFenom::fetch()` and
`{$.fetch()}`) remembers its result in `pbFenom\Markup`, and under `auto_escape` a value
equal to a remembered string is printed as it is:

```php
$block = $fenom->fetch('bids.tpl', $bids);            // remembered
$fenom->display('page.tpl', ['bids_html' => $block]);  // {$bids_html} prints the block
```

Only the exact bytes count. A concatenation, `trim()`, `str_replace()` or a modifier make a
new string, and it is escaped again. A host that joins rendered pieces marks the result:

```php
$html = '';
foreach ($items as $item) {
    $html .= $fenom->fetch('item.tpl', $item);
}
$html = \pbFenom\Markup::mark($html);   // only for marked pieces and literal markup
```

Output of a template rendered without `auto_escape` is never remembered: it may hold raw
input. A remembered string is printed with the quotes of its text as entities
(`Markup::textQuotes()`), so an equal string in an attribute value cannot close it; tags,
comments, `<script>` and `<style>` are left as they are. The registry keeps 8 MiB of
strings and drops the oldest first. Without `auto_escape` nothing changes.

# Extends test operator

```php
$fenom->addTest($name, $code);
```

# Add template provider

Бывает так что шаблны не хранятся на файловой сиситеме, а хранятся в некотором хранилище, например, в базе данных MySQL.
В этом случае шаблонизатору нужно описать как забирать шаблоны из хранилища, как проверять дату изменения шаблона и где хранить кеш шаблонов (опционально).
Эту задачу берут на себя Providers, это объекты реальзующие интерфейс `pbFenom\ProviderInterface`.

# Extends accessor

# Extends cache

Изначально pbFenom не расчитывался на то что кеш скомпиленых шаблонов может располагаться не на файловой системе.
Однако, в теории, есть возможность реализовать свое кеширование для скомпиленых шаблонов без переопределения шаблонизатора.
Речь идет о своем протоколе, отличным от `file://`, который [можно определить](http://php.net/manual/en/class.streamwrapper.php) в PHP.

Ваш протол должени иметь класс реализации протокола как указан в документации [Stream Wrapper](http://www.php.net/manual/en/class.streamwrapper.php).
Класс протокола может иметь не все указанные в документации методы. Вот список методов, необходимых шаблонизатору:

* [CacheStreamWrapper::stream_open](http://www.php.net/manual/en/streamwrapper.stream-open.php)
* [CacheStreamWrapper::stream_write](http://www.php.net/manual/en/streamwrapper.stream-write.php)
* [CacheStreamWrapper::stream_close](http://www.php.net/manual/en/streamwrapper.stream-close.php)
* [CacheStreamWrapper::rename](http://www.php.net/manual/en/streamwrapper.rename.php)

For `include`:

* [CacheStreamWrapper::stream_stat](http://www.php.net/manual/en/streamwrapper.stream-stat.php)
* [CacheStreamWrapper::stream_read](http://www.php.net/manual/en/streamwrapper.stream-read.php)
* [CacheStreamWrapper::stream_eof](http://www.php.net/manual/en/streamwrapper.stream-eof.php)

**Note**
(On 2014-05-13) Zend OpCacher doesn't support custom protocols except `file://` and `phar://`.

For example,

```php
$this->setCacheDir("redis://hash/compiled/");
```

* `$cache = fopen("redis://hash/compiled/XnsbfeDnrd.php", "w");`
* `fwrite($cache, "... <template content> ...");`
* `fclose($cache);`
* `rename("redis://hash/compiled/XnsbfeDnrd.php", "redis://hash/compiled/main.php");`
