<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge — measures what osTicket does with the text of internal notes (T-07).
//
// Test stands only. It creates one made-up ticket and prints JSON. Not part of a release.
// Usage: tests/stand/run_note_probe.sh <version>

if (PHP_SAPI !== 'cli' || getenv('OSTICKET_TEST_MODE') !== '1') {
    exit(1);
}
chdir('/var/www/html');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require 'main.inc.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.staff.php';

const REF = 'saf-20261223-abc123';

function visible_text($html)
{
    $doc = new DOMDocument();
    $marked = preg_replace('~<br\s*/?>~i', "\n", $html);
    @$doc->loadHTML('<?xml encoding="utf-8"><div id="saf">' . $marked . '</div>');
    return trim($doc->textContent);
}

function row($sql)
{
    return db_fetch_array(db_query($sql));
}

function ticket_times($id)
{
    return row('SELECT updated, lastupdate FROM ' . TICKET_TABLE . ' WHERE ticket_id=' . (int) $id);
}

function add_note($ticket, $staff, $body, $more = array())
{
    $errors = array();
    $vars = $more + array('title' => 'AI note', 'note' => $body);
    $note = $ticket->postNote($vars, $errors, $staff, false);
    if (!$note) {
        return array('error' => 'not stored');
    }
    $stored = row('SELECT body, format, title, source, flags, staff_id FROM ' . THREAD_ENTRY_TABLE
        . ' WHERE id=' . (int) $note->getId());
    $entry = ThreadEntry::lookup($note->getId());
    $stored['shown'] = $entry->getBody()->display('html');
    $stored['visible'] = visible_text($stored['shown']);
    return $stored;
}

$staff = Staff::objects()->order_by('staff_id')->first();
$errors = array();
$ticket = Ticket::create(array(
    'name' => 'Erika Beispiel', 'email' => 'probe@example.com', 'subject' => 'Probe',
    'message' => 'Probe', 'source' => 'API',
), $errors, 'API', false, false);
if (!$ticket) {
    fwrite(STDERR, json_encode($errors) . "\n");
    exit(1);
}
$out = array('version' => THIS_VERSION, 'php' => PHP_VERSION);

// 1. Where can the correlation id live? With and without a signed-in agent ($thisstaff).
$places = array(
    'html_comment' => array(new HtmlThreadEntryBody('Text <!-- ref:' . REF . ' -->'), array()),
    'data_attribute' => array(
        new HtmlThreadEntryBody('Text <span data-saf-ref="' . REF . '">x</span>'), array()),
    'visible_tag_html' => array(new HtmlThreadEntryBody('Text<br>[ref:' . REF . ']'), array()),
    'visible_tag_text' => array(new TextThreadEntryBody("Text\n[ref:" . REF . ']'), array()),
    'title' => array(new HtmlThreadEntryBody('Text'), array('title' => 'AI note [ref:' . REF . ']')),
    'source_column' => array(new HtmlThreadEntryBody('Text'), array('source' => REF)),
);
foreach (array('no_agent' => null, 'agent' => $staff) as $mode => $agent) {
    $GLOBALS['thisstaff'] = $agent;
    foreach ($places as $name => $case) {
        $stored = add_note($ticket, $staff, $case[0], $case[1]);
        $out['places'][$name][$mode] = array(
            'in_database' => strpos(json_encode($stored), REF) !== false,
            'visible_to_staff' => strpos($stored['visible'] . $stored['title'], REF) !== false,
            'stored' => $stored['body'],
        );
    }
}
$GLOBALS['thisstaff'] = null;

// 2. Is the text kept exactly? Each text is written in three ways.
$texts = array(
    'angle_brackets' => "Connect to <server name> with <b>bold</b>\nif a < b && c > d",
    'placeholder' => 'Use <your-host> and <server name> & "x" < 5',
    'entities' => 'The page shows &lt;b&gt; and &amp;amp;',
    'quotes' => 'He said "yes" and it\'s 5 > 3',
    'script' => "<script>alert(1)</script> after\n<!-- hidden --> end",
    'spaces_and_tab' => "a  b\tc\n    indented",
    'empty_line' => "a\n\nb",
    'many_empty_lines' => "\n\na\n\n\n\nb\n\n",
    'long_line' => str_repeat('0123456789', 20) . "\nend",
    'umlauts' => 'Grüße, Привет, 你好, €, …, «quote», №',
    'degree' => 'It is 25 °C here',
    'copyright' => 'A © and ® here',
    'check_mark' => 'A ✔ here',
    'sun_2600' => 'A ☀ here',
    'emoji_1f600' => 'A 😀 here',
    'emoji_newer' => 'A 🫠 here',
    'above_ffff' => "before \u{20000} after AIB1-abc",
);
// Would a numeric reference such as "&#176;" protect the characters that osTicket removes?
$numeric = function ($text) {
    return preg_replace_callback('/[^\x00-\x7F]/u', function ($m) {
        return '&#' . mb_ord($m[0], 'UTF-8') . ';';
    }, $text);
};
$escape = function ($text) {
    return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
};
foreach ($texts as $name => $text) {
    $ways = array(
        'text_raw' => new TextThreadEntryBody($text),
        'text_escaped' => new TextThreadEntryBody($escape($text)),
        'text_escaped_numeric' => new TextThreadEntryBody($numeric($escape($text))),
        'html_escaped_once' => new HtmlThreadEntryBody(nl2br($escape($text), false)),
        'html_escaped_twice' => new HtmlThreadEntryBody(nl2br($escape($escape($text)), false)),
        'html_escaped_three_times' => new HtmlThreadEntryBody(
            nl2br($escape($escape($escape($text))), false)),
        'html_numeric_escaped_twice' => new HtmlThreadEntryBody(
            nl2br($escape($numeric($escape($text))), false)),
    );
    foreach ($ways as $way => $body) {
        $stored = add_note($ticket, $staff, $body);
        $out['texts'][$name][$way] = array(
            'exact' => $stored['visible'] === trim($text),
            'stored' => $stored['body'],
            'visible' => $stored['visible'],
        );
    }
}

// Long notes: is everything stored and given back?
foreach (array(64000, 66000, 251000) as $size) {
    $text = str_repeat("0123456789\n", (int) ($size / 11)) . 'END-' . REF;
    foreach (array('text_escaped', 'html_escaped_once') as $way) {
        $body = $way === 'text_escaped' ? new TextThreadEntryBody($escape($text))
            : new HtmlThreadEntryBody(nl2br($escape($text), false));
        $stored = add_note($ticket, $staff, $body);
        $out['long_notes'][$size][$way] = isset($stored['error']) ? $stored : array(
            'characters_in_column' => strlen($stored['body']),
            'complete_when_read' => strpos($stored['visible'], REF) !== false,
            'exact' => $stored['visible'] === $text,
            'characters_when_read' => strlen($stored['visible']) . ' of ' . strlen($text),
        );
    }
}
$column = row("SELECT COLUMN_TYPE c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()"
    . " AND TABLE_NAME='" . THREAD_ENTRY_TABLE . "' AND COLUMN_NAME='body'");
$out['body_column'] = $column['c'];

// 3. Which activity moves the ticket's own time stamps?
$id = $ticket->getId();
$steps = array(
    'internal_note' => function () use ($ticket, $staff) {
        add_note($ticket, $staff, new HtmlThreadEntryBody('Time'));
    },
    'staff_reply' => function () use ($ticket, $staff) {
        $errors = array();
        $vars = array('response' => 'Reply', 'staffId' => $staff->getId(), 'poster' => $staff);
        $ticket->postReply($vars, $errors, false, false);
    },
    'customer_message' => function () use ($ticket) {
        $errors = array();
        $ticket->postMessage(
            array('userId' => $ticket->getOwnerId(), 'message' => 'Message'), 'API', false);
    },
);
foreach ($steps as $name => $step) {
    sleep(2);
    $before = ticket_times($id);
    $step();
    $after = ticket_times($id);
    $out['time_stamps'][$name] = array(
        'updated_moves' => $before['updated'] !== $after['updated'],
        'lastupdate_moves' => $before['lastupdate'] !== $after['lastupdate'],
    );
}

// 4. Time zone of the stored values.
$zone = row('SELECT NOW() now, UTC_TIMESTAMP() utc, @@session.time_zone session, @@global.time_zone global');
$out['time_zone'] = $zone + array('php' => date_default_timezone_get());
$charset = row("SELECT CHARACTER_SET_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()"
    . " AND TABLE_NAME='" . THREAD_ENTRY_TABLE . "' AND COLUMN_NAME='body'");
$out['body_charset'] = $charset['c'];
$engine = row("SELECT ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()"
    . " AND TABLE_NAME='" . TICKET_TABLE . "'");
$out['ticket_engine'] = $engine['e'];

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
