<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: tests of the classes that need no osTicket. Run: php tests/unit/run.php
// Everything else is tested on real osTicket stands (repository adapter-osticket, tests/stand/).

declare(strict_types=1);

use AiBridge\{ApiError, Correlation, Cursor, Db, Input, Keys, ListCursor, Network, SearchText, Settings, Text, Write};

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

/** Stands in for osTicket's class: removes the degree sign as 1.18.5 and 1.17.9 do. */
final class Format
{
    public static bool $isNew = true;

    public static function strip_emoticons(string $text): string
    {
        return self::$isNew ? str_replace(array("\u{00B0}", "\u{00BA}"), '', $text) : $text;
    }
}

const DBNAME = 'test';
const TABLE_PREFIX = 'ost_';
const FORM_FIELD_TABLE = 'ost_form_field';
const FORM_SEC_TABLE = 'ost_form';
const THIS_VERSION = 'v1.18.4';

/** Stands in for the plugin's settings: every box is ticked. */
final class AiBridgeConfig
{
    public const APPLY = array('status', 'priority');

    public function get(string $name): string
    {
        return '1';
    }
}

/** Stands in for osTicket's database functions; the lock can be taken but, if wanted, not released. */
final class FakeDatabase
{
    public static bool $isLost = false;
    public static int $error = 2006;
}

function db_query(string $sql, bool $log): array|false
{
    return FakeDatabase::$isLost ? false : array(array('value' => '1'));
}

function db_fetch_array(array &$rows): ?array
{
    return array_shift($rows);
}

function db_errno(): int
{
    return FakeDatabase::$error;
}

function db_real_escape(string $value, bool $quote): string
{
    return "'" . addslashes($value) . "'";
}

foreach (array('api_error', 'keys', 'network', 'text', 'correlation', 'cursor', 'input', 'log', 'db', 'write', 'settings',
    'search_text', 'list_cursor') as $name) {
    require __DIR__ . "/../../include/plugins/ai-bridge/lib/$name.php";
}

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function refused(callable $call, string $code = 'VALIDATION_ERROR'): void
{
    try {
        $call();
    } catch (ApiError $e) {
        same($code, $e->errorCode);
        return;
    }
    throw new RuntimeException("expected $code");
}

$keyA = str_repeat('0123456789abcdef', 4);
$keyB = strrev($keyA);

$tests = array(
    'a key matches only its own kind' => function () use ($keyA, $keyB) {
        $stored = array('reading' => array(Keys::hash($keyA), ''), 'action' => array('', Keys::hash($keyB)));
        same('reading', Keys::match($keyA, $stored));
        same('action', Keys::match($keyB, $stored));
        same(null, Keys::match(strtoupper($keyA), $stored));
    },
    'an empty key never matches' => function () {
        same(null, Keys::match('', array('reading' => array('', ''), 'action' => array(''))));
        same(null, Keys::match('', array('reading' => array(Keys::hash('')), 'action' => array())));
    },
    'the stored hash is not a key' => function () use ($keyA) {
        same(null, Keys::match(Keys::hash($keyA), array('reading' => array(Keys::hash($keyA)), 'action' => array())));
        same(false, Keys::isStrong(Keys::hash($keyA)));
    },
    'equal stored keys are all refused' => function () use ($keyA) {
        $hash = Keys::hash($keyA);
        same(null, Keys::match($keyA, array('reading' => array($hash), 'action' => array($hash))));
    },
    'weak keys are refused' => function () use ($keyA) {
        same(true, Keys::isStrong($keyA));
        foreach (array('', 'short', str_repeat('a', 64), "$keyA\n", "$keyA ", str_repeat($keyA, 3)) as $key) {
            same(false, Keys::isStrong($key));
        }
    },
    'networks' => function () {
        same(true, Network::contains(array('192.0.2.0/24'), '192.0.2.200'));
        same(false, Network::contains(array('192.0.2.0/25'), '192.0.2.200'));
        same(true, Network::contains(array('192.0.2.7'), '::ffff:192.0.2.7'));
        same(true, Network::contains(array('2001:db8::/33'), '2001:db8:7fff::1'));
        same(false, Network::contains(array('2001:db8::/33'), '2001:db8:8000::1'));
        same(false, Network::contains(array('192.0.2.0/24'), '2001:db8::1'));
        same(false, Network::contains(array(), '192.0.2.1'));
        same(false, Network::contains(array('192.0.2.0/24'), ''));
        foreach (array('192.0.2.0/33', '192.0.2.0/', '192.0.2', 'example.test', '1.2.3.4/8/8', '', '1.2.3.4/-1') as $bad) {
            same(false, Network::isValid($bad));
        }
        same(true, Network::isPrivate('172.18.0.4'));
        same(false, Network::isPrivate('192.0.2.1'));
    },
    'a proxy list that trusts everybody' => function () {
        same(true, Network::trustsEverybody(array('10.0.0.1', '*')));
        same(true, Network::trustsEverybody(array('::/0')));
        same(true, Network::trustsEverybody(array('0.0.0.0/1', '128.0.0.0/1')));
        same(false, Network::trustsEverybody(array('10.0.0.0/8', 'fc00::/7', '10.0.0.1')));
    },
    'the header for HTTPS counts only from a trusted proxy' => function () {
        $header = array('HTTP_X_FORWARDED_PROTO' => 'https');
        same(true, Network::isHttps($header, '10.0.0.1', array('10.0.0.1')));
        same(false, Network::isHttps($header, '10.0.0.2', array('10.0.0.1')));
        same(false, Network::isHttps($header, '10.0.0.2', array()));
        same(false, Network::isHttps($header, '10.0.0.2', array('*')));
        same(false, Network::isHttps(array('HTTP_X_FORWARDED_PROTO' => 'http'), '10.0.0.1', array('10.0.0.1')));
        same(true, Network::isHttps(array('HTTPS' => 'on'), '', array()));
        same(false, Network::isHttps(array('HTTPS' => 'off'), '', array()));
    },
    'the correlation id survives a round trip' => function () {
        same(array('Text', 'AIB1-abc.12:3'), Correlation::split(Correlation::mark("Text\n", 'AIB1-abc.12:3')));
        same(array('', 'AIB1-abc'), Correlation::split('[ref:AIB1-abc]'));
    },
    'only the last line is a mark' => function () {
        $quoted = "They wrote:\n[ref:AIB1-fake]\nand more";
        same(array($quoted, null), Correlation::split($quoted));
        same(array($quoted, 'AIB1-real'), Correlation::split(Correlation::mark($quoted, 'AIB1-real')));
        same(array('see [ref:AIB1-fake]', null), Correlation::split('see [ref:AIB1-fake]'));
        same(array("a\n[ref:short]", null), Correlation::split("a\n[ref:short]"));
    },
    'readable form of lost characters' => function () {
        same('20 degrees C, "a" (c) (warning)', Text::readable("20 \u{00B0}C, «a» © \u{1F6A8}"));
        same('45 degrees', Text::readable("45\u{00B0}"));
        same('Danke (thumbs up)', Text::readable("Danke \u{1F44D}\u{1F3FD}"));
        same('a  b', Text::readable("a \u{1F995} b"));
        same('„a“ – b » c', Text::readable('„a“ – b » c'));
    },
    'the degree sign stays where osTicket keeps it' => function () {
        Format::$isNew = false;
        same("20 \u{00B0}C", Text::readable("20 \u{00B0}C"));
        same(array(), Text::lostCharacters("20 \u{00B0}C"));
        Format::$isNew = true;
        same(array('U+00B0', 'U+1F600'), Text::lostCharacters("\u{00B0}\u{1F600}\u{00B0}"));
    },
    'texts of a request' => function () {
        same("a\nb\tc", Text::accept('body', "a\r\nb\tc"));
        foreach (array('', " \n", null, 7, array(), "a\0b", "a\x1bb", "\xff", "a\u{0085}b") as $bad) {
            refused(static fn () => Text::accept('body', $bad));
        }
        same(60000, strlen(Text::accept('body', str_repeat('a', 60000))));
        refused(static fn () => Text::accept('body', str_repeat('a', 60001)));
        refused(static fn () => Text::accept('body', str_repeat('<', 15001)));
    },
    'plain text comes back exactly' => function () {
        foreach (array('<b>&amp; "x" \'y\'', '&lt;', "a\n\tb", '</p><script>') as $text) {
            same($text, Text::fromStored(Text::escaped($text), 'text'));
        }
        same('', Text::fromStored('-', 'html'));
    },
    'HTML becomes plain text' => function () {
        same("Hello\n\nWorld & <you>", Text::fromHtml("<p>Hello</p>\n<p>World &amp; &lt;you&gt;</p>"));
        same("one\ntwo", Text::fromHtml("<div>one</div>\n<div>two</div>"));
        same("a\nb", Text::fromHtml('a<br />b'));
        same("- x\n\n- y", preg_replace("/\n+/", "\n\n", Text::fromHtml('<ul><li>x</li><li>y</li></ul>')));
        same("if a:\n    b", Text::fromHtml("<pre>if a:\n    b</pre>"));
        same('safe', Text::fromHtml('<script>alert(1)</script>safe<!-- note --><style>p{}</style>'));
        same("line 1\nline 2", Text::fromHtml("line 1\nline 2"));
    },
    'the hash for finding a reply ignores white space only' => function () {
        same(Text::matchHash("a  b\n\nc "), Text::matchHash("a b\nc"));
        same(false, Text::matchHash('a b') === Text::matchHash('ab'));
        same(hash('sha256', 'a b'), Text::matchHash(" a\n b"));
    },
    'the cursor' => function () {
        $cursor = new Cursor(array(1, 2, 3), array(4, 5, 6), 7);
        same($cursor->encode(), Cursor::decode($cursor->encode())->encode());
        $other = static fn ($data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $bad = array('', 'x', '!!', $other(array('v' => 2, 'f' => array(1, 2, 3), 'n' => array(1, 2, 3), 'a' => 0)),
            $other(array('v' => 1, 'f' => array(1, 2, '3'), 'n' => array(1, 2, 3), 'a' => 0)),
            $other(array('v' => 1, 'f' => array(1, 2, -3), 'n' => array(1, 2, 3), 'a' => 0)),
            $other(array('v' => 1, 'f' => array(1, 2), 'n' => array(1, 2, 3), 'a' => 0)));
        foreach ($bad as $text) {
            refused(static fn () => Cursor::decode($text));
        }
    },
    'the cursor of a list' => function () {
        $text = (new ListCursor(20261223091502, 7, 'abc'))->encode();
        same($text, ListCursor::decode($text, 'abc')->encode());
        refused(static fn () => ListCursor::decode($text, 'abd'));
        refused(static fn () => ListCursor::decode((new Cursor(array(1, 2, 3), array(4, 5, 6), 7))->encode(), 'abc'));
        refused(static fn () => Cursor::decode($text));
        refused(static fn () => ListCursor::decode('x', 'abc'));
        refused(static fn () => ListCursor::decode(Cursor::pack(array('v' => 2, 'p' => array('1', 2), 'q' => 'abc')), 'abc'));
    },
    'the words of a search' => function () {
        $of = static fn ($text) => SearchText::of($text, 3, array('the', 'this'));
        same('+connection* +refused*', $of(" connection  refused\n")->expression());
        same('+read* +only* +2026* +someone* +example* +test* +ERR_CONN*',
            $of('read-only, (2026.1.3) <someone@example.test> ERR_CONN')->expression());
        same(array(array('connection'), array('The', 'db', '1', '3')), array($of('(The) connection db 1.3')->words,
            $of('(The) connection db 1.3')->ignored));
        foreach (array('+', '"', '((', '+-*', '@@ x', '~ > <', "\u{A0}") as $nothing) {
            same(array(), $of($nothing)->words);
        }
        foreach (array('a"b"cde" OR', '+abc -def', 'abc* @5', "abc') OR 1=1 -- ", 'abc\\', 'abc"+def*') as $attack) {
            same(1, preg_match('/^\+\w+\*( \+\w+\*)*\z/u', $of($attack)->expression()));
        }
        same(array('%key\\_100%'), $of('key_100%')->patterns());
        same(array('abc'), $of('abc abc')->words);
        same(array(str_repeat('a', 85)), $of(str_repeat('a', 85))->ignored);
        same('+Größe* +ошибка*', $of("Gr\u{F6}\u{DF}e ошибка")->expression());
    },
    'a word the database connection cannot carry' => function () {
        $search = SearchText::of("abc-\u{20000} abc\u{20000}def \u{20000}\u{20001}\u{20002} \u{1F600}", 3, array());
        same(array('abc'), $search->words);
        same(array("\u{20000}", "abc\u{20000}def", "\u{20000}\u{20001}\u{20002}"), $search->ignored);
    },
    'the time limit belongs to the search only' => function () {
        $stopped = static function (callable $query, int $error): ?string {
            FakeDatabase::$isLost = true;
            FakeDatabase::$error = $error;
            try {
                $query();
            } catch (ApiError $e) {
                return $e->errorCode;
            } catch (RuntimeException $e) {
                return null;
            } finally {
                FakeDatabase::$isLost = false;
                FakeDatabase::$error = 2006;
            }
            throw new LogicException('expected an error');
        };
        foreach (array(1969, 3024, 188) as $error) {
            same(null, $stopped(static fn () => Db::rows('SELECT 1'), $error));
        }
        same(array(array('value' => '1')), Db::rows('SELECT 1'));
    },
    'values of a request' => function () {
        $in = new Input(array('id' => 5, 'text' => '5', 'time' => '2026-12-23T09:15:02Z', 'ids' => array(1, 2), 'n' => null));
        same(5, $in->id('id'));
        same(5, $in->queryNumber('text', 1));
        same(gmmktime(9, 15, 2, 12, 23, 2026), $in->time('time'));
        same(array(1, 2), $in->ids('ids', 2));
        refused(static fn () => $in->id('text'));
        refused(static fn () => $in->ids('ids', 1));
        refused(static fn () => $in->time('text'));
        refused(static fn () => $in->time('n', false));
        refused(static fn () => $in->id('missing'));
        $in->finish();
        refused(static fn () => (new Input(array('typo' => 1)))->finish());
        same(null, $in->time('missing', false));
        refused(static fn () => (new Input(array('t' => '2026-02-30T00:00:00Z')))->time('t'));
        refused(static fn () => (new Input(array('t' => "abcdefgh\n")))->match('t', Correlation::PATTERN));
        refused(static fn () => (new Input(array('limit' => '0')))->limit());
        refused(static fn () => (new Input(array('limit' => array('1'))))->limit());
    },
    'a text that is not complete' => function () {
        // osTicket's columns hold 65,535 bytes. The database drops the rest without an error, at a whole character.
        $cut = static fn (string $stored) => Text::fromColumn($stored, Text::fromHtml($stored));
        same(array('Short', false), $cut('<p>Short</p>'));
        same(false, $cut(str_repeat('a', 65531))[1]);
        foreach (array(str_repeat('a', 65535), str_repeat("\u{20AC}", 21845), 'a' . str_repeat("\u{20AC}", 21844),
            'aa' . str_repeat("\u{E4}", 32766)) as $full) {
            same(array($full, true), $cut($full));
        }
        same(array('b', true), $cut('b<i>' . str_repeat(' ', 65531)));
        // A column that somebody has made larger: here only the limit of an answer counts.
        same(array(str_repeat('a', 70000), false), $cut(str_repeat('a', 70000)));
        same(array(str_repeat('a', 100000), true), $cut(str_repeat('a', 100001)));
    },
    'the hash of a reply' => function () {
        same(Text::matchHash('a b c'), Text::matchHash(" a \u{A0}\u{2003}b\r\n\t\u{3000}c\n"));
        same(true, Text::matchHash('ab') !== Text::matchHash("a\u{180E}b"));
        same(hash('sha256', 'ab'), Text::matchHash('ab'));
        $unsure = Text::unsureCharacters("Gro\u{DF}e Gru\u{308}\u{DF}e, \u{439} \u{2126} \u{4E2D}");
        same(Text::canNormalize() ? array() : array('U+0308', 'U+2126'), $unsure);
        if (Text::canNormalize()) {
            same(Text::matchHash("\u{FC}"), Text::matchHash("u\u{308}"));
        }
    },
    'variables of the mail template' => function () {
        same(array('%{'), Text::variables('a %{signature} b'));
        same(array('%{'), Text::variables('a %%7Bsignature%7D'));
        same(array(), Text::variables('100 % {x} https://example.test/?a=%7Bid%7D'));
    },
    'a connection lost after the work' => function () {
        $lose = static function (): string {
            FakeDatabase::$isLost = true;
            return 'done';
        };
        try {
            same('done', Db::withTicketLock(1, $lose));
            FakeDatabase::$isLost = false;
            same(false, Write::hasStarted());
            Db::withTicketLock(1, static fn () => Write::once(static function () use ($lose) {
                $lose();
                throw new RuntimeException('gone');
            }));
            throw new LogicException('expected an error');
        } catch (ApiError $e) {
            same(array('INTERNAL_ERROR', 'unknown'), array($e->errorCode, $e->stored));
            same(true, Write::hasStarted());
        } finally {
            FakeDatabase::$isLost = false;
        }
    },
    'an osTicket version nobody has tested' => function () {
        $settings = new Settings(new AiBridgeConfig());
        same(false, Settings::isTestedVersion());
        same(array(), $settings->applyFields());
        same(false, $settings->repliesOn());
    },
    'the setup knows the same osTicket versions as the plugin' => function () {
        require_once __DIR__ . '/../../installer/versions/version.php';
        $tested = $outdated = array();
        foreach (OsTicketVersion::series() as $series) {
            $rules = OsTicketVersion::of("$series.0");
            array_push($tested, ...$rules->tested());
            array_push($outdated, ...$rules->outdated());
            foreach ($rules->tested() as $version) {
                same(true, str_starts_with($version, "$series."));
            }
        }
        $plugin = new ReflectionClass(Settings::class);
        same(array(), array_merge(array_diff($plugin->getConstant('TESTED'), $tested),
            array_diff($tested, $plugin->getConstant('TESTED'))));
        same(array(), array_merge(array_diff($plugin->getConstant('OUTDATED'), $outdated),
            array_diff($outdated, $plugin->getConstant('OUTDATED'))));
        same(null, OsTicketVersion::of('1.15.8'));
        same(null, OsTicketVersion::of('2.0'));
    },
    'the start of the setup is readable for an old PHP' => function () {
        $start = (string) file_get_contents(__DIR__ . '/../../installer/setup.php');
        same(0, preg_match('/readonly|\bfn\b|match|=>|: ?(void|never|string)\b|\?->/', $start));
    },
    'the map of changes' => function () {
        $names = array('status_id', 'team_id');
        $map = static fn ($value, $nullable) => (new Input(array('set' => $value)))->idMap('set', $names, $nullable);
        same(array('status_id' => 3), $map(array('status_id' => 3), false));
        same(array('team_id' => null), $map(array('team_id' => null), true));
        foreach (array(array(), array('team_id' => null), array('other' => 1), array('team_id' => true), 'x') as $bad) {
            refused(static fn () => $map($bad, false));
        }
    },
);

$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok    $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  $name: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
}
printf("%d tests, %d failed\n", count($tests), $failed);
exit($failed ? 1 : 0);
