<?php

// ckl10n's extractor: a POT for the NUL-separated files on stdin, from
// civistrings' parsers. Angular partials, .aff.html included, yield their ts()
// calls alone: Afform looks up a layout's bare text in core's catalog only.

declare(strict_types=1);

// The error level civistrings' own entry point sets: its parsers predate PHP 8.
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);

require __DIR__ . '/vendor/autoload.php';

use Civi\Strings\Parser\JsParser;
use Civi\Strings\Parser\MgdPhpParser;
use Civi\Strings\Parser\PhpTreeParser;
use Civi\Strings\Parser\SettingParser;
use Civi\Strings\Parser\SmartyParser;
use Civi\Strings\Pot;

/** One entry per msgctxt and msgid; civistrings' Pot keys by msgid alone and drops the rest. */
final class ContextPot extends Pot
{
    public function add($string)
    {
        if (is_string($string['file'] ?? null)) {
            $string['files'] = [$string['file']];
            unset($string['file']);
        }
        $string = array_merge($this->defaults, $string);
        $key = ($string['msgctxt'] ?? '') . "\x04" . $string['msgid'];
        $existing = $this->strings[$key] ?? null;
        if ($existing === null) {
            $string['weight'] = $this->nextWeight++;
            $this->strings[$key] = $string;
            return;
        }
        // gettext allows one entry per id, so a plural call and a singular one share the plural entry.
        $kept = isset($string['msgid_plural']) && !isset($existing['msgid_plural']) ? $string : $existing;
        $kept['files'] = array_values(array_unique(array_merge($existing['files'], $string['files'])));
        $kept['weight'] = $existing['weight'];
        $this->strings[$key] = $kept;
    }
}

if (count($argv) !== 2) {
    fwrite(STDERR, "usage: php extract.php PROJECT < file-list\n");
    exit(2);
}

$php = new PhpTreeParser();
$parsers = [
    'js' => new JsParser(),
    'managed' => new MgdPhpParser(),
    'php' => $php,
    'setting' => new SettingParser(),
    'smarty' => new SmartyParser($php),
];

$pot = new ContextPot(getcwd());
foreach (array_filter(explode("\0", (string) stream_get_contents(STDIN)), 'strlen') as $file) {
    $kind = match (true) {
        (bool) preg_match('/\.(js|html)$/', $file) => 'js',
        (bool) preg_match('/\.(tpl|hlp)$/', $file) => 'smarty',
        str_ends_with($file, '.civix.php') => null,
        str_ends_with($file, '.setting.php') => 'setting',
        str_ends_with($file, '.mgd.php') => 'managed',
        str_ends_with($file, '.php') => 'php',
        default => null,
    };
    // A listed file that is gone is an uncommitted deletion; any other miss is an error.
    if ($kind === null || (!file_exists($file) && !is_link($file))) {
        continue;
    }
    $source = file_get_contents($file);
    if ($source === false) {
        fwrite(STDERR, "extract.php: cannot read $file\n");
        exit(1);
    }
    $parsers[$kind]->parse($file, $source, $pot);
    // A managed message template carries Smarty text, translated through {ts} at send time.
    if ($kind === 'managed' && str_contains($source, '{ts')) {
        $parsers['smarty']->parse($file, $source, $pot);
    }
}

echo "msgid \"\"\nmsgstr \"\"\n",
    '"Project-Id-Version: ', addcslashes($argv[1], '"\\'), "\\n\"\n",
    "\"MIME-Version: 1.0\\n\"\n",
    "\"Content-Type: text/plain; charset=UTF-8\\n\"\n",
    "\"Content-Transfer-Encoding: 8bit\\n\"\n\n",
    $pot->toString();
