<?php

declare(strict_types=1);

namespace App\Declarative;

use App\Branches\BranchException;

/**
 * Splits a declarative schema file into statements and refuses, BEFORE
 * anything is executed, whatever is not a definition of the allow list:
 *
 *   create / alter / drop  table, index, function, procedure, policy, type, sequence, view
 *   grant / revoke <privileges> on <object>     (never a role membership, never on a database)
 *   comment on
 *
 * (`alter table ... enable | disable | force row level security` is an
 * `alter table`.) Everything else is refused: psql commands (any backslash
 * outside a literal), `copy`, `do`, `select`, `insert`, `set`, `alter system`,
 * roles, databases, extensions, schemas, triggers, `create table ... as`,
 * materialized views.
 *
 * The splitter reads strings, quoted identifiers, dollar quoted bodies and
 * (nested) comments the way PostgreSQL does. A quote that follows an odd
 * number of backslashes inside a string is refused: it is the one place
 * where `E'...'` and a standard string end differently, so every statement
 * handed to the server is exactly one statement whatever the session says.
 */
class StatementGuard
{
    private const OBJECTS = 'table|index|function|procedure|policy|type|sequence|view';

    /** Never granted from a schema file. */
    private const GRANT_TARGETS_REFUSED = ['database', 'tablespace', 'foreign', 'language', 'large', 'parameter'];

    /**
     * @return list<string> the statements of the file, in order, without their final semicolon
     *
     * @throws BranchException `statement_refused` (422)
     */
    public function statements(string $sql, string $file): array
    {
        $statements = [];

        foreach ($this->split($sql, $file) as $index => [$raw, $skeleton]) {
            $reason = $this->refusal($skeleton);

            if ($reason !== null) {
                throw $this->refuse($file, 'statement '.($index + 1).' is refused ('.$reason.')');
            }

            $statements[] = $raw;
        }

        return $statements;
    }

    /**
     * Why the statement is refused, or null. The skeleton is the statement
     * in lower case with its literals, quoted identifiers and comments
     * replaced by placeholders: a keyword found there is a keyword.
     */
    private function refusal(string $skeleton): ?string
    {
        if (preg_match('/^create (or replace )?(unique )?('.self::OBJECTS.')\b/', $skeleton, $match) === 1) {
            if ($match[2] !== '' && $match[3] !== 'index') {
                return 'not an allowed definition';
            }

            if ($match[1] !== '' && ! in_array($match[3], ['function', 'procedure', 'view'], true)) {
                return 'not an allowed definition';
            }

            // `create table ... as select` runs a query: only a list of columns defines a table.
            if ($match[3] === 'table' && preg_match('/\b(as|execute)\b/', $this->withoutParentheses($skeleton)) === 1) {
                return 'create table ... as runs a query';
            }

            return null;
        }

        if (preg_match('/^(alter|drop) ('.self::OBJECTS.')\b/', $skeleton) === 1) {
            return null;
        }

        if (preg_match('/^comment on\b/', $skeleton) === 1) {
            return null;
        }

        if (preg_match('/^(grant|revoke) /', $skeleton) === 1) {
            if (preg_match('/^(?:grant|revoke) (?:grant option for )?[a-z_ ,()"]+? on ([a-z]+)\b/', $skeleton, $match) !== 1) {
                return 'only privileges on an object are granted, never a role';
            }

            return in_array($match[1], self::GRANT_TARGETS_REFUSED, true) ? 'privileges on a '.$match[1].' are not granted here' : null;
        }

        return 'only create / alter / drop of a table, index, function, policy, type, sequence or view, grant / revoke and comment are allowed';
    }

    /**
     * @return list<array{0: string, 1: string}> statement, skeleton
     */
    private function split(string $sql, string $file): array
    {
        $statements = [];
        $raw = '';
        $skeleton = '';
        $length = strlen($sql);
        $i = 0;

        $flush = function () use (&$statements, &$raw, &$skeleton): void {
            $clean = trim((string) preg_replace('/\s+/', ' ', strtolower($skeleton)));

            if ($clean !== '') {
                $statements[] = [trim($raw), $clean];
            }

            $raw = '';
            $skeleton = '';
        };

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($char === "\0") {
                throw $this->refuse($file, 'a NUL byte');
            }

            if ($char === '-' && $next === '-') {
                $end = $i + strcspn($sql, "\r\n", $i);
                $skeleton .= ' ';
                $raw .= ' ';
                $i = $end;

                continue;
            }

            if ($char === '/' && $next === '*') {
                $i = $this->endOfComment($sql, $i, $file);
                $skeleton .= ' ';
                $raw .= ' ';

                continue;
            }

            if ($char === "'") {
                $end = $this->endOfString($sql, $i, $file);
                $raw .= substr($sql, $i, $end - $i);
                $skeleton .= "''";
                $i = $end;

                continue;
            }

            if ($char === '"') {
                $end = $this->endOfIdentifier($sql, $i, $file);
                $raw .= substr($sql, $i, $end - $i);
                $skeleton .= '"i"';
                $i = $end;

                continue;
            }

            // `$tag$ ... $tag$`; a `$` inside an identifier (a$b) or a parameter ($1) opens nothing.
            if ($char === '$' && ($i === 0 || ! $this->identifierCharacter($sql[$i - 1]))
                && preg_match('/\G\$(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)?\$/', $sql, $match, 0, $i) === 1) {
                $close = strpos($sql, $match[0], $i + strlen($match[0]));

                if ($close === false) {
                    throw $this->refuse($file, 'a dollar quoted string is not closed');
                }

                $end = $close + strlen($match[0]);
                $raw .= substr($sql, $i, $end - $i);
                $skeleton .= '$$';
                $i = $end;

                continue;
            }

            if ($char === '\\') {
                throw $this->refuse($file, 'a backslash outside a literal (psql commands are not SQL)');
            }

            if ($char === ';') {
                $flush();
                $i++;

                continue;
            }

            $raw .= $char;
            $skeleton .= $char;
            $i++;
        }

        $flush();

        return $statements;
    }

    private function endOfComment(string $sql, int $start, string $file): int
    {
        $depth = 0;
        $length = strlen($sql);

        for ($i = $start; $i < $length - 1; $i++) {
            $pair = $sql[$i].$sql[$i + 1];

            if ($pair === '/*') {
                $depth++;
                $i++;
            } elseif ($pair === '*/') {
                $depth--;
                $i++;

                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        throw $this->refuse($file, 'a comment is not closed');
    }

    private function endOfString(string $sql, int $start, string $file): int
    {
        $length = strlen($sql);
        $backslashes = 0;

        for ($i = $start + 1; $i < $length; $i++) {
            $char = $sql[$i];

            if ($char === "\0") {
                throw $this->refuse($file, 'a NUL byte');
            }

            if ($char === '\\') {
                $backslashes++;

                continue;
            }

            if ($char === "'") {
                if ($backslashes % 2 === 1) {
                    throw $this->refuse($file, 'a quote after a backslash inside a string (write the quote twice instead)');
                }

                if (($sql[$i + 1] ?? '') === "'") {
                    $i++;
                } else {
                    return $i + 1;
                }
            }

            $backslashes = 0;
        }

        throw $this->refuse($file, 'a string is not closed');
    }

    private function endOfIdentifier(string $sql, int $start, string $file): int
    {
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($sql[$i] === "\0") {
                throw $this->refuse($file, 'a NUL byte');
            }

            if ($sql[$i] === '"') {
                if (($sql[$i + 1] ?? '') === '"') {
                    $i++;
                } else {
                    return $i + 1;
                }
            }
        }

        throw $this->refuse($file, 'a quoted identifier is not closed');
    }

    private function identifierCharacter(string $char): bool
    {
        return preg_match('/[A-Za-z0-9_$\x80-\xff]/', $char) === 1;
    }

    private function withoutParentheses(string $skeleton): string
    {
        do {
            $skeleton = (string) preg_replace('/\([^()]*\)/', ' ', $skeleton, -1, $count);
        } while ($count > 0);

        return $skeleton;
    }

    private function refuse(string $file, string $what): BranchException
    {
        return new BranchException('statement_refused', "Schema file {$file}: {$what}.", 422);
    }
}
