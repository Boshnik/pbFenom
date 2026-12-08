Модификатор lower
==============

Переводит строку в нижний регистр. Является эквивалентом функции PHP [mb_strtolower()](https://www.php.net/manual/ru/function.mb-strtolower.php)
с кодировкой `pbFenom::$charset` (по умолчанию `UTF-8`), поэтому преобразуются и не-ASCII буквы.
`null` даёт пустую строку.
Имеет псевданим `low`.

```smarty
{set $name = "Bzick"}

{$name}         выведет Bzick
{$name|lower}   выведет bzick
{$name|low}      выведет bzick

{"Привет Мир"|lower}   выведет привет мир
```

Байты, недопустимые в кодировке `pbFenom::$charset`, заменяются на `?`.
