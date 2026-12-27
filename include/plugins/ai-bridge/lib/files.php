<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: attachments of entries, and reading a file.

namespace AiBridge;

final class Files
{
    /** osTicket moves a very long text to an inline text file and leaves the entry empty. */
    private const HOLDS_TEXT = "(a.inline = 1 AND f.type IN ('text/html', 'text/plain') AND LENGTH(e.body) = 0)";

    /** @return array<int, array> attachments by entry id */
    public static function ofEntries(array $entryIds): array
    {
        $rows = Db::rows('SELECT a.id, a.object_id, a.name AS given, f.name, f.type, f.size FROM ' . ATTACHMENT_TABLE
            . ' a JOIN ' . FILE_TABLE . ' f ON f.id = a.file_id JOIN ' . THREAD_ENTRY_TABLE . ' e ON e.id = a.object_id'
            . " WHERE a.type = 'H' AND a.object_id IN ? AND NOT " . self::HOLDS_TEXT . ' ORDER BY a.id', array($entryIds));
        $files = array();
        foreach ($rows as $row) {
            $files[(int) $row['object_id']][] = self::describe($row);
        }
        return $files;
    }

    /** @return array{0: string, 1: bool} the text osTicket moved out of the entry, and whether all of it is there */
    public static function longText(int $entryId): array
    {
        $rows = Db::rows('SELECT a.file_id, f.size FROM ' . ATTACHMENT_TABLE . ' a JOIN ' . FILE_TABLE . ' f ON f.id = a.file_id'
            . ' JOIN ' . THREAD_ENTRY_TABLE . " e ON e.id = a.object_id WHERE a.type = 'H' AND a.object_id = ? AND "
            . self::HOLDS_TEXT . ' ORDER BY a.id', array($entryId));
        $text = '';
        $isComplete = $rows !== array();
        foreach ($rows as $row) {
            $data = self::data((int) $row['file_id']);
            $isComplete = $isComplete && strlen($data) === (int) $row['size'];
            $text .= $data;
        }
        return array($text, $isComplete);
    }

    private static function data(int $fileId): string
    {
        $file = \AttachmentFile::lookup($fileId);
        return $file ? (string) $file->getData() : '';
    }

    public static function describe(array $row): array
    {
        return array(
            'attachment_id' => (int) $row['id'],
            'filename' => mb_scrub(Text::decode((string) ($row['given'] ?: $row['name'])), 'UTF-8'),
            'mime' => (string) $row['type'],
            'size_bytes' => (int) $row['size'],
        );
    }

    /** The bytes, if the attachment belongs to something the bot may see. */
    public static function read(int $attachmentId, Bot $bot, int $maxBytes): string
    {
        $row = Db::row('SELECT a.id, a.object_id, a.type AS kind, a.file_id, a.inline, f.type, f.size FROM ' . ATTACHMENT_TABLE
            . ' a JOIN ' . FILE_TABLE . ' f ON f.id = a.file_id WHERE a.id = ?', array($attachmentId));
        if (!$row || !$bot->visibleOf(self::ticketsOf($row))) {
            throw new ApiError('NOT_FOUND');
        }
        if ((int) $row['size'] > $maxBytes) {
            throw new ApiError('PAYLOAD_TOO_LARGE');
        }
        $data = self::data((int) $row['file_id']);
        if (strlen($data) !== (int) $row['size']) {
            throw new \RuntimeException('stored file is incomplete');
        }
        return $data;
    }

    /** @return int[] */
    private static function ticketsOf(array $row): array
    {
        $objectId = (int) $row['object_id'];
        if ($row['kind'] === 'E') {
            return Fields::ticketsWithFile($objectId, (int) $row['file_id']);
        }
        return Db::ids('SELECT th.object_id FROM ' . ATTACHMENT_TABLE . ' a JOIN ' . FILE_TABLE . ' f ON f.id = a.file_id JOIN '
            . THREAD_ENTRY_TABLE . ' e ON e.id = a.object_id JOIN ' . THREAD_TABLE . " th ON th.id = e.thread_id WHERE a.id = ?"
            . " AND a.type = 'H' AND th.object_type IN ('T', 'C') AND (e.flags & ?) = 0 AND NOT " . self::HOLDS_TEXT,
            array((int) $row['id'], \ThreadEntry::FLAG_HIDDEN));
    }
}
