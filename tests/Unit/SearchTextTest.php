<?php

namespace Tests\Unit;

use App\Support\MemberSearch;
use App\Support\SearchText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Search text rules without a database: Arabic letter folding, harakat
 * and tatweel, digits, LIKE escaping, and how MemberSearch reads a text.
 * The SQL side of the same rules is tested against the real database in
 * Tests\Feature\Http\MemberSearchTest.
 */
class SearchTextTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function names(): array
    {
        return [
            'hamza above' => ['أحمد', 'احمد'],
            'hamza below' => ['إسلام', 'اسلام'],
            'madda' => ['آمنة', 'امنه'],
            'wasla' => ['ٱبن', 'ابن'],
            'taa marbuta' => ['فاطمة', 'فاطمه'],
            'alef maqsura' => ['مصطفى', 'مصطفي'],
            'waw hamza' => ['مؤمن', 'مومن'],
            'yaa hamza' => ['هانئ', 'هاني'],
            'harakat' => ['مُحَمَّدٌ', 'محمد'],
            'tanween and sukun' => ['سَعْدًا', 'سعدا'],
            'superscript alef' => ['هٰذا', 'هذا'],
            'tatweel' => ['محـــمد', 'محمد'],
            'latin case' => ['John SMITH', 'john smith'],
            'spaces' => ["  أحمد   علي \t", 'احمد علي'],
            'already plain' => ['احمد', 'احمد'],
        ];
    }

    #[DataProvider('names')]
    public function test_names_are_normalised(string $input, string $expected): void
    {
        $this->assertSame($expected, SearchText::normalizeName($input));
    }

    public function test_arabic_indic_and_persian_digits_become_latin(): void
    {
        $this->assertSame('0123456789', SearchText::normalizeDigits('٠١٢٣٤٥٦٧٨٩'));
        $this->assertSame('0123456789', SearchText::normalizeDigits('۰۱۲۳۴۵۶۷۸۹'));
        $this->assertSame('abc 059', SearchText::normalizeDigits('abc ٠٥٩'));
    }

    public function test_phone_separators_are_removed(): void
    {
        $this->assertSame('0599123456', SearchText::normalizePhone(' 059-912 3456 '));
        $this->assertSame('0599123456', SearchText::normalizePhone('٠٥٩٩-١٢٣ ٤٥٦'));
    }

    public function test_like_wildcards_and_the_escape_character_are_escaped(): void
    {
        $this->assertSame('100!%', SearchText::escapeLike('100%'));
        $this->assertSame('a!_b', SearchText::escapeLike('a_b'));
        $this->assertSame('a!!b', SearchText::escapeLike('a!b'));
        $this->assertSame('a\\b', SearchText::escapeLike('a\\b'), 'A backslash is not special with ESCAPE \'!\'.');
        $this->assertSame('%!%!_!!%', SearchText::containsPattern('%_!'));
    }

    public function test_the_sql_expressions_use_only_portable_functions_and_trusted_columns(): void
    {
        $name = SearchText::nameSql('members.name');
        $this->assertStringStartsWith('REPLACE(', $name);
        $this->assertStringContainsString('LOWER(members.name)', $name);
        $this->assertSame(count(SearchText::REMOVED) + count(SearchText::LETTER_MAP), substr_count($name, 'REPLACE('));

        $phone = SearchText::phoneSql('members.phone');
        $this->assertSame(2 + 20, substr_count($phone, 'REPLACE('));
        $this->assertSame("x LIKE ? ESCAPE '!'", SearchText::likeSql('x'));

        $this->expectException(\InvalidArgumentException::class);
        SearchText::nameSql("name'); DROP TABLE members; --");
    }

    public function test_an_empty_text_searches_nothing(): void
    {
        $search = MemberSearch::fromInput('   ');
        $this->assertTrue($search->isValid());
        $this->assertSame(MemberSearch::TYPE_ALL, $search->type);
        $this->assertSame(MemberSearch::TYPE_ALL, MemberSearch::fromInput(null)->type);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int|null}>
     */
    public static function memberNumbers(): array
    {
        return [
            'hash' => ['#123', '123', 123],
            'hash with zeros' => ['#000123', '123', 123],
            'M-' => ['M-123', '123', 123],
            'lower m-' => ['m-45', '45', 45],
            'arabic digits' => ['#١٢٣', '123', 123],
            'zero' => ['#0', '0', null],
            'too large' => ['#'.str_repeat('9', 30), str_repeat('9', 30), null],
        ];
    }

    #[DataProvider('memberNumbers')]
    public function test_member_number_forms_search_the_id_only(string $input, string $value, ?int $id): void
    {
        $search = MemberSearch::fromInput($input);

        $this->assertTrue($search->isValid());
        $this->assertSame(MemberSearch::TYPE_NUMBER, $search->type);
        $this->assertSame($value, $search->value);
        $this->assertSame($id, $search->memberId);
    }

    public function test_three_or_more_digits_search_the_phone_and_the_id(): void
    {
        $search = MemberSearch::fromInput(' ٠٥٩-٩ 12 ');

        $this->assertSame(MemberSearch::TYPE_PHONE, $search->type);
        $this->assertSame('059912', $search->value);
        $this->assertSame(59912, $search->memberId);
    }

    public function test_fewer_than_three_digits_are_refused(): void
    {
        $search = MemberSearch::fromInput('12');

        $this->assertFalse($search->isValid());
        $this->assertStringContainsString('3 أرقام', $search->error);
    }

    public function test_names_need_two_characters_after_normalisation(): void
    {
        $this->assertFalse(MemberSearch::fromInput('أ')->isValid());
        $this->assertFalse(MemberSearch::fromInput('أَ')->isValid(), 'A harakah does not count as a character.');
        $this->assertFalse(MemberSearch::fromInput('ـ ـ')->isValid());

        $search = MemberSearch::fromInput('أحـمَد');
        $this->assertTrue($search->isValid());
        $this->assertSame(MemberSearch::TYPE_NAME, $search->type);
        $this->assertSame('احمد', $search->value);
    }

    public function test_texts_longer_than_100_characters_are_refused(): void
    {
        $this->assertTrue(MemberSearch::fromInput(str_repeat('ب', 100))->isValid());

        $search = MemberSearch::fromInput(str_repeat('ب', 101));
        $this->assertFalse($search->isValid());
        $this->assertStringContainsString('100', $search->error);
    }

    public function test_mixed_letters_and_digits_are_a_name_search(): void
    {
        $search = MemberSearch::fromInput('احمد 2');

        $this->assertSame(MemberSearch::TYPE_NAME, $search->type);
        $this->assertSame('احمد 2', $search->value);
    }
}
