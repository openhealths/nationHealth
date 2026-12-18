<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Dictionary;

use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A renamed code keeps its earlier values in the dictionary, and a stored record names it the way it was worded when
 * the record was created.
 */
class BasicDictionaryVersionTest extends TestCase
{
    private const string NAME = 'eHealth/LOINC/observation_codes';

    private const array VERSIONS = [
        ['code' => '29463-7', 'description' => 'Вага', 'is_active' => false, 'inserted_at' => '2023-01-10T09:00:00Z'],
        ['code' => '29463-7', 'description' => 'Вага тіла', 'is_active' => false, 'inserted_at' => '2026-03-05T15:12:00Z'],
        ['code' => '29463-7', 'description' => 'Маса тіла', 'is_active' => true, 'inserted_at' => '2026-09-01T08:00:00Z'],
    ];

    /**
     * Moments a record could have been created at, with the wording in force then.
     *
     * @return array
     */
    public static function creationMoments(): array
    {
        return [
            'before every version' => ['2022-12-31T23:59:59Z', 'Вага'],
            'between the first and the second version' => ['2025-06-01T12:00:00Z', 'Вага'],
            'a second before the second version' => ['2026-03-05T15:11:59Z', 'Вага'],
            'exactly when the second version was added' => ['2026-03-05T15:12:00Z', 'Вага тіла'],
            'after every version' => ['2026-12-01T00:00:00Z', 'Маса тіла'],
            'as a stored record shows it, in local time' => ['05.03.2026 17:12', 'Вага тіла'],
        ];
    }

    /**
     * The value in force at the creation moment names the code, whatever order the values are listed in.
     *
     * @param  string  $createdAt
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('creationMoments')]
    public function test_a_code_is_worded_as_it_was_when_the_record_was_created(string $createdAt, string $expected): void
    {
        foreach (self::permutations(self::VERSIONS) as $values) {
            $order = self::listed($values);
            $catalogue = self::catalogue($values);

            $this->assertSame($expected, $catalogue->descriptionAt(self::NAME, '29463-7', $createdAt), $order);
            $this->assertSame(
                ['29463-7' => $expected],
                $catalogue->getMultipleFormatted([self::NAME], onlyActive: false, at: $createdAt)->toArray()[self::NAME],
                $order,
            );
        }
    }

    /**
     * A page without a stored record, such as a form, shows the active value.
     *
     * @return void
     */
    public function test_without_a_creation_moment_the_active_wording_is_used(): void
    {
        foreach (self::permutations(self::VERSIONS) as $values) {
            $order = self::listed($values);
            $catalogue = self::catalogue($values);

            $this->assertSame('Маса тіла', $catalogue->descriptionAt(self::NAME, '29463-7', null), $order);
            $this->assertSame(['29463-7' => 'Маса тіла'], $catalogue->getMultipleFormatted([self::NAME])->toArray()[self::NAME], $order);
        }
    }

    /**
     * A code withdrawn since the record was created has no active value, yet the record still names it.
     *
     * @return void
     */
    public function test_a_withdrawn_code_is_still_named_on_a_stored_record(): void
    {
        $catalogue = self::catalogue([
            ...self::VERSIONS,
            ['code' => '8302-2', 'description' => 'Зріст', 'is_active' => false, 'inserted_at' => '2023-01-10T09:00:00Z'],
        ]);

        $this->assertSame('Зріст', $catalogue->descriptionAt(self::NAME, '8302-2', '2025-06-01T12:00:00Z'));
        $this->assertSame(
            ['29463-7' => 'Вага', '8302-2' => 'Зріст'],
            $catalogue->getMultipleFormatted([self::NAME], onlyActive: false, at: '2025-06-01T12:00:00Z')->toArray()[self::NAME],
        );
    }

    /**
     * A value without its date is left out while the code has dated values, so the wording does not depend on where
     * the undated value is listed.
     *
     * @return void
     */
    public function test_an_undated_value_does_not_change_the_wording_in_any_order(): void
    {
        $values = [
            ['code' => '29463-7', 'description' => 'Маса', 'is_active' => false],
            ['code' => '29463-7', 'description' => 'Вага', 'is_active' => false, 'inserted_at' => '2023-01-10T09:00:00Z'],
            ['code' => '29463-7', 'description' => 'Маса тіла', 'is_active' => true, 'inserted_at' => '2026-09-01T08:00:00Z'],
        ];

        foreach (self::permutations($values) as $order) {
            $catalogue = self::catalogue($order);

            $this->assertSame('Вага', $catalogue->descriptionAt(self::NAME, '29463-7', '2025-06-01T12:00:00Z'), self::listed($order));
            $this->assertSame('Маса тіла', $catalogue->descriptionAt(self::NAME, '29463-7', null), self::listed($order));
        }
    }

    /**
     * Values without a date cannot be ordered in time, so the active one is read, and the first listed among equals.
     *
     * @return void
     */
    public function test_values_without_a_date_fall_back_to_the_active_one(): void
    {
        $catalogue = self::catalogue([
            ['code' => '8302-2', 'description' => 'Зріст', 'is_active' => false],
            ['code' => '8302-2', 'description' => 'Довжина тіла', 'is_active' => true],
            ['code' => '8867-4', 'description' => 'Частота серцевих скорочень', 'is_active' => true],
            ['code' => '8867-4', 'description' => 'Пульс', 'is_active' => true, 'inserted_at' => null],
        ]);

        $this->assertSame('Довжина тіла', $catalogue->descriptionAt(self::NAME, '8302-2', '2025-06-01T12:00:00Z'));
        $this->assertSame('Довжина тіла', $catalogue->descriptionAt(self::NAME, '8302-2', null));
        $this->assertSame('Частота серцевих скорочень', $catalogue->descriptionAt(self::NAME, '8867-4', '2025-06-01T12:00:00Z'));
    }

    /**
     * Every order the given values can be listed in.
     *
     * @param  array  $values
     * @return array
     */
    private static function permutations(array $values): array
    {
        if (count($values) <= 1) {
            return [$values];
        }

        $permutations = [];

        foreach ($values as $index => $value) {
            $rest = $values;
            unset($rest[$index]);

            foreach (self::permutations(array_values($rest)) as $permutation) {
                $permutations[] = [$value, ...$permutation];
            }
        }

        return $permutations;
    }

    /**
     * The order of the values, for a failure message.
     *
     * @param  array  $values
     * @return string
     */
    private static function listed(array $values): string
    {
        return implode(', ', array_column($values, 'description'));
    }

    /**
     * A catalogue holding one dictionary with the given values.
     *
     * @param  array  $values
     * @return BasicDictionaryCollection
     */
    private static function catalogue(array $values): BasicDictionaryCollection
    {
        return new BasicDictionaryCollection([['name' => self::NAME, 'is_active' => true, 'values' => $values]]);
    }
}
