<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: answers of osTicket's forms, by field name, and files in form fields.

namespace AiBridge;

final class Fields
{
    private const HIDDEN = array('password', 'files', 'info', 'break');
    private const FLAG_ENABLED = 0x00001;
    private const FLAG_STAFF_SEES = 0x01000;
    /** Not text a person typed, or already in the answer: files are listed, a thread field is the first message. */
    private const ELSEWHERE = array('files', 'info', 'break', 'thread');
    private const NO = array('', '0', 'no', 'false', 'off');

    /**
     * @param string $type T ticket, U customer, O organisation
     * @return array<int, array<string, array{value: ?string, value_id: ?string}>> object id, field name
     */
    public static function answers(string $type, array $objectIds, array $names): array
    {
        if (!$objectIds || !$names) {
            return array();
        }
        $rows = Db::rows('SELECT e.object_id, e.id AS entry_id, f.id AS field_id, f.name, v.value, v.value_id FROM '
            . FORM_ENTRY_TABLE . ' e JOIN ' . FORM_ANSWER_TABLE . ' v ON v.entry_id = e.id JOIN ' . FORM_FIELD_TABLE . ' f ON f.id = v.field_id'
            . ' WHERE e.object_type = ? AND e.object_id IN ? AND f.name IN ? AND f.type NOT IN ?'
            . ' ORDER BY e.sort DESC, e.id DESC', array($type, $objectIds, $names, self::HIDDEN));
        $found = array();
        foreach ($rows as $row) {
            $found[(int) $row['object_id']][$row['name']] = $row;
        }
        return $found;
    }

    /** @return array<string, array{0: string, 1: bool}> readable values, and whether the end of each is missing; a
     * field without an answer is left out */
    public static function readable(string $type, ?int $objectId, array $names): array
    {
        $values = array();
        foreach (self::answers($type, $objectId ? array($objectId) : array(), $names)[$objectId] ?? array() as $name => $row) {
            $found = Text::fromColumn((string) $row['value'], self::text($row['value']));
            if ($found[0] !== '' || $found[1]) {
                $values[$name] = $found;
            }
        }
        return $values;
    }

    /** @return array{0: object, 1: string[]} the values by name, and the names of those whose end is missing */
    public static function split(array $values): array
    {
        return array((object) array_map(static fn ($value) => $value[0], $values),
            array_map('strval', array_keys(array_filter($values, static fn ($value) => $value[1]))));
    }

    /**
     * How many filled fields of the ticket, visible to staff, are not in the answer. Neither names nor values.
     *
     * @param string[] $names the fields that the answer shows; a field without a name is never among them
     */
    public static function omitted(int $ticketId, array $names): int
    {
        $sent = self::answers('T', array($ticketId), array_values(array_filter($names)))[$ticketId] ?? array();
        $sent = array_map(self::place(...), array_values($sent));
        $rows = Db::rows('SELECT e.id AS entry_id, f.id AS field_id, f.type, v.value FROM ' . FORM_ENTRY_TABLE . ' e JOIN '
            . FORM_ANSWER_TABLE . ' v ON v.entry_id = e.id JOIN ' . FORM_FIELD_TABLE . ' f ON f.id = v.field_id'
            . " WHERE e.object_type = 'T' AND e.object_id = ? AND (f.flags & ?) = ? AND f.type NOT IN ?",
            array($ticketId, self::FLAG_ENABLED | self::FLAG_STAFF_SEES, self::FLAG_ENABLED | self::FLAG_STAFF_SEES,
                self::ELSEWHERE));
        return count(array_filter($rows,
            static fn ($row) => self::isFilled($row) && !in_array(self::place($row), $sent, true)));
    }

    /** One field on one form of the ticket. Names are not enough: they can be empty or used twice. */
    private static function place(array $row): string
    {
        return $row['entry_id'] . '-' . $row['field_id'];
    }

    /** An empty checkbox is stored as 0. */
    private static function isFilled(array $row): bool
    {
        return $row['type'] === 'bool' ? self::isYes($row) : self::text($row['value']) !== '';
    }

    /** Whether a checkbox or choice says yes. */
    public static function isYes(?array $answer): bool
    {
        $value = (string) ($answer['value'] ?? '');
        $choices = json_decode($value, true);
        if (is_array($choices)) {
            $value = (string) (array_key_first($choices) ?? '');
        }
        return !in_array(strtolower(trim($value)), self::NO, true);
    }

    /** The ticket's priority field with its answer. */
    public static function priority(\Ticket $ticket): ?object
    {
        foreach (\DynamicFormEntry::forTicket($ticket->getId()) as $form) {
            foreach ($form->getFields() as $field) {
                if ($field->get('name') === 'priority') {
                    return $field;
                }
            }
        }
        return null;
    }

    /** Files of the ticket's file fields that staff can see. */
    public static function files(int $ticketId): array
    {
        $files = array();
        foreach (self::fileAnswers('e.object_id = ?', array($ticketId)) as $answer) {
            $names = (array) json_decode((string) $answer['value'], true);
            $rows = Db::rows('SELECT a.id, a.file_id, a.name AS given, f.name, f.type, f.size FROM ' . ATTACHMENT_TABLE . ' a JOIN '
                . FILE_TABLE . " f ON f.id = a.file_id WHERE a.type = 'E' AND a.object_id = ? AND a.file_id IN ?"
                . ' ORDER BY a.id', array(self::attachmentKey($answer), array_map('intval', array_keys($names))));
            foreach ($rows as $row) {
                // osTicket stores equal files once, under the first name; the answer has the name used here.
                $row['given'] = $names[$row['file_id']] ?? $row['given'];
                $files[] = Files::describe($row) + array('field' => $answer['name']);
            }
        }
        return $files;
    }

    /** The tickets to which a file of a form field belongs. osTicket's key is not unique (E-17). */
    public static function ticketsWithFile(int $attachmentKey, int $fileId): array
    {
        $tickets = array();
        foreach (self::fileAnswers('v.value LIKE ?', array('%"' . $fileId . '"%')) as $answer) {
            $named = array_key_exists($fileId, (array) json_decode((string) $answer['value'], true));
            if ($named && self::attachmentKey($answer) === $attachmentKey) {
                $tickets[] = (int) $answer['object_id'];
            }
        }
        return $tickets;
    }

    private static function fileAnswers(string $condition, array $values): array
    {
        return Db::rows('SELECT e.id AS entry_id, e.object_id, f.id AS field_id, f.name, v.value FROM ' . FORM_ENTRY_TABLE
            . ' e JOIN ' . FORM_ANSWER_TABLE . ' v ON v.entry_id = e.id JOIN ' . FORM_FIELD_TABLE . ' f ON f.id = v.field_id'
            . " WHERE e.object_type = 'T' AND f.type = 'files' AND (f.flags & ?) = ? AND v.value IS NOT NULL AND $condition"
            . ' ORDER BY e.id, f.sort', array(
                self::FLAG_ENABLED | self::FLAG_STAFF_SEES, self::FLAG_ENABLED | self::FLAG_STAFF_SEES, ...$values));
    }

    private static function attachmentKey(array $answer): int
    {
        return abs(crc32('E' . $answer['field_id'] . $answer['entry_id']));
    }

    /** Choices are stored as {"key": "Label"}, long texts as HTML. */
    private static function text(?string $value): string
    {
        $value = (string) $value;
        $choices = json_decode($value, true);
        if (is_array($choices)) {
            return implode(', ', array_filter($choices, 'is_string'));
        }
        return Text::fromHtml($value);
    }
}
