Basic usage
==========

## Install pbFenom

### Composer

pbFenom is a fork of [fenom/fenom](https://github.com/fenom-template/fenom) under its own
namespace, so it can coexist with the original in one process. Add it to `composer.json`:

```json
{
    "require": {
        "pageblocks/fenom": "^1.0"
    }
}
```
and update the project's dependencies: `composer update`.

### Manual Installation

Clone pbFenom to any directory: `git clone https://github.com/Boshnik/pbFenom.git`.

pbFenom uses [PSR-4](https://github.com/php-fig/fig-standards/blob/master/accepted/PSR-4-autoloader.md) autoloading standard.
Include Composer's autoloader or use any PSR-4 compatible autoloader:

```php
require_once '/path/to/vendor/autoload.php';
```

## Setup pbFenom

Create an object via factory method
```php
$fenom = pbFenom::factory('/path/to/templates', '/path/to/compiled/template', $options);
```

Create an object via `new` operator
```php
$fenom = new pbFenom(new pbFenom\Provider('/path/to/templates'));
$fenom->setCompileDir('/path/to/template/cache');
$fenom->setOptions($options);
```

* `/path/to/templates` — directory, where stores your templates.
* `/path/to/template/cache` — directory, where stores compiled templates in PHP files.
* `$options` - bit-mask or array of [pbFenom settings](./configuration.md#template-settings).

### Use pbFenom

Output template
```php
$fenom->display("template/name.tpl", $vars);
```

Get the result of rendering the template
```php
$result = $fenom->fetch("template/name.tpl", $vars);
```

An array of names renders a chain, as if each template had `{extends}` on the next one:
the last name is the base layout, and the blocks of the earlier ones override its blocks.
`$fenom->fetch(["page.tpl", "layout.tpl"], $vars)` renders `layout.tpl` with the blocks of
`page.tpl`.

Create the pipeline of rendering into callback
```php
$fenom->pipe(
    "template/sitemap.tpl",
    $vars,
    $callback = [new SplFileObject("/tmp/sitemap.xml", "w"), "fwrite"], // pipe to file /tmp/sitemap.xml
    $chunk_size = 1e6 // chunk size for callback
);
```

Compile a template from a string, e.g. one kept in a database
```php
$tpl = $fenom->compileCode('<b>{$title}</b>', 'chunk:42');
$result = $tpl->fetch($vars);
```

The name is used in error messages. `compileCode()` stores nothing on disk, and the
template it returns is compiled again on the next call. The third argument adds
[options](./configuration.md#template-settings) for this template only, as the second
argument of `getTemplate()` does — for instance the
[sandbox](./configuration.md#sandboxing-untrusted-templates) and escaping for code that
editors of the site can change:

```php
$tpl = $fenom->compileCode($code, 'chunk:42', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE);
```

The templates it reaches through `{include}`, `{insert}`, `{extends}`, `{use}`, `{import}`
and `{$.fetch()}` are compiled with the same options; `$fenom` itself keeps none of them.
A template compiled from a string has no name to be loaded by, so it cannot extend a
parent chosen at render time (`{extends $parent}`); `{extends "parent.tpl"}` works.
