<?php

namespace App\Support;

/**
 * How a member search text is read (MemberSearchService runs it):
 *
 * - empty: no text filter;
 * - "#123", "M-123" (any case, Arabic/Persian digits allowed): exact
 *   membership number (members.id) only;
 * - digits only once spaces and dashes are removed, 3 or more: part of
 *   the phone number (stored spaces and dashes ignored), or exactly the
 *   membership number;
 * - anything else: part of the name, after SearchText::normalizeName,
 *   at least 2 characters.
 *
 * An invalid text gives an Arabic error and no query is run.
 */
final class MemberSearch
{
    public const MAX_LENGTH = 100;

    public const MIN_NAME_LENGTH = 2;

    public const MIN_PHONE_DIGITS = 3;

    public const TYPE_ALL = 'all';

    public const TYPE_NUMBER = 'number';

    public const TYPE_PHONE = 'phone';

    public const TYPE_NAME = 'name';

    /** Larger ids cannot exist (the BIGINT range starts failing above it). */
    private const MAX_ID_DIGITS = 18;

    private function __construct(
        public readonly string $type,
        public readonly string $value = '',
        public readonly ?int $memberId = null,
        public readonly ?string $error = null,
    ) {}

    public static function fromInput(?string $input): self
    {
        $text = trim((string) $input);

        if ($text === '') {
            return new self(self::TYPE_ALL);
        }

        if (mb_strlen($text, 'UTF-8') > self::MAX_LENGTH) {
            return self::invalid('نص البحث طويل جداً، الحد الأقصى '.self::MAX_LENGTH.' حرف.');
        }

        $digits = SearchText::normalizeDigits($text);

        // "#123" / "M-123": the membership number and nothing else.
        if (preg_match('/^(?:#|m-)\s*0*(\d+)$/iu', $digits, $match)) {
            return new self(self::TYPE_NUMBER, $match[1], self::memberId($match[1]));
        }

        $phone = SearchText::normalizePhone($text);
        if ($phone !== '' && ctype_digit($phone)) {
            if (strlen($phone) < self::MIN_PHONE_DIGITS) {
                return self::invalid('أدخل '.self::MIN_PHONE_DIGITS.' أرقام على الأقل للبحث بالجوال، أو اكتب رقم العضوية بالصيغة #123.');
            }

            return new self(self::TYPE_PHONE, $phone, self::memberId($phone));
        }

        $name = SearchText::normalizeName($text);
        if (mb_strlen($name, 'UTF-8') < self::MIN_NAME_LENGTH) {
            return self::invalid('أدخل حرفين على الأقل للبحث بالاسم.');
        }

        return new self(self::TYPE_NAME, $name);
    }

    public function isValid(): bool
    {
        return $this->error === null;
    }

    private static function invalid(string $error): self
    {
        return new self(self::TYPE_ALL, error: $error);
    }

    /** The digits as a members.id, or null when no member can have it. */
    private static function memberId(string $digits): ?int
    {
        $digits = ltrim($digits, '0');

        if ($digits === '' || strlen($digits) > self::MAX_ID_DIGITS) {
            return null;
        }

        return (int) $digits;
    }
}
