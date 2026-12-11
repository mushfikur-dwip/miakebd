<?php

namespace App\Support\Adviser;

/**
 * Reads the last line of the AI's answer (2026-12-06):
 *
 *     <show ids="12,55" mood="found">
 *
 * It names the products to show as cards under her message and the pose
 * the mascot takes. The line is taken out before a customer sees the text.
 *
 * Why a line and not a tool: the current models refuse a request that
 * forces a tool call, so "which cards" cannot be demanded as one. A line
 * of her own text can always be asked for. Nothing in it is trusted: the
 * ids are numbers for AdviserBrain to check against what she really looked
 * up, and a mood she made up falls back to what the ids say.
 *
 * Her text is also cleaned of the markdown marks the panel would print as
 * they are (**, __, #, backticks).
 */
final class AdviserShow
{
    public const FOUND    = 'found';
    public const CARING   = 'caring';
    public const HANDOVER = 'handover';

    /** The mascot's poses for an answer (adviserMoods.js). */
    public const MOODS = [self::FOUND, self::CARING, self::HANDOVER];

    /** Cards under one answer. */
    public const MAX = 6;

    private const LINE = '/`?<\s*show\b([^>]*)>(?:\s*<\/\s*show\s*>)?`?/iu';

    /**
     * @return array{text: string, ids: array<int,int>, mood: string}
     */
    public static function read(string $text): array
    {
        $ids  = [];
        $mood = null;

        // Wherever she put it, and however many times: the last one counts.
        if (preg_match_all(self::LINE, $text, $lines) > 0) {
            $attributes = (string) end($lines[1]);

            if (preg_match('/\bids\s*=\s*["\']([^"\']*)["\']/i', $attributes, $found) === 1) {
                $ids = self::ids($found[1]);
            }
            if (preg_match('/\bmood\s*=\s*["\']\s*([a-z]+)\s*["\']/i', $attributes, $found) === 1) {
                $mood = strtolower($found[1]);
            }

            $text = preg_replace(self::LINE, "\n", $text) ?? '';
        }

        if ($mood !== self::HANDOVER) {
            // "found" with nothing to show is not found.
            $mood = $ids !== [] ? self::FOUND : self::CARING;
        }

        return ['text' => self::plain($text), 'ids' => $ids, 'mood' => $mood];
    }

    /** @return array<int,int> whole positive numbers, once each, six at most */
    private static function ids(string $list): array
    {
        $ids = [];

        foreach (explode(',', $list) as $item) {
            $item = trim($item);

            if (preg_match('/^[1-9]\d{0,9}$/', $item) === 1) {
                $ids[(int) $item] = (int) $item;
            }
        }

        return array_slice(array_values($ids), 0, self::MAX);
    }

    private static function plain(string $text): string
    {
        $text  = str_replace(["\r\n", "\r"], "\n", $text);
        $text  = str_replace(['**', '__', '`'], '', $text);
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);
            $line = preg_replace('/^\s{0,3}#{1,6}\s+/u', '', $line) ?? $line;
            $line = preg_replace('/^(\s*)[*•]\s+/u', '$1- ', $line) ?? $line;

            $lines[] = $line;
        }

        $text = implode("\n", $lines);
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
