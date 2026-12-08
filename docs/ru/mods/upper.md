Модификатор upper
==============

Переводит строку в верхний регистр. Является эквивалентом функции PHP [mb_strtoupper()](https://www.php.net/manual/ru/function.mb-strtoupper.php)
с кодировкой `pbFenom::$charset` (по умолчанию `UTF-8`), поэтому преобразуются и не-ASCII буквы.
`null` даёт пустую строку.
Имеет псевдоним `up`.

```smarty
{var $name = "Bzick"}

{$name}         выводит Bzick
{$name|upper}   выводит BZICK
{$name|up}      выводит BZICK

{"Привет Мир"|upper}   выводит ПРИВЕТ МИР
```

Используется полное юникодное преобразование регистра: `straße` становится `STRASSE`. Байты,
недопустимые в кодировке `pbFenom::$charset`, заменяются на `?`.
