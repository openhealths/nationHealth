<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Dictionary;

use App\Services\Dictionary\Collections\ServiceCollection;
use App\Services\Dictionary\DictionaryManager;
use App\Services\Dictionary\ServiceSearch;
use Mockery;
use Tests\TestCase;

class ServiceSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $manager = Mockery::mock(DictionaryManager::class);
        $manager->shouldReceive('services')->andReturn(new ServiceCollection([
            [
                'id' => 'group',
                'code' => 'K41005',
                'name' => 'Радіоізотопне дослідження',
                'is_active' => true,
                'request_allowed' => true,
                'groups' => [],
                'services' => [
                    $this->service('allowed', '37003-00', 'Обстеження судин нижніх кінцівок'),
                    $this->service('inactive', '37004-00', 'Обстеження неактивне', isActive: false),
                    $this->service('not-allowed', '37005-00', 'Обстеження без направлення', isRequestAllowed: false),
                ],
            ],
            [
                'id' => 'group-not-allowed',
                'code' => 'LAB000',
                'name' => 'Лабораторна діагностика',
                'is_active' => true,
                'request_allowed' => false,
                'groups' => [],
                'services' => [$this->service('nested', '96200-06', 'Введення засобу, інсулін')],
            ],
        ]));
        $this->instance(DictionaryManager::class, $manager);
    }

    public function test_group_is_found_by_its_code_and_name(): void
    {
        $this->assertSame(['group'], $this->foundIds('k41005'));
        $this->assertSame(['group'], $this->foundIds('радіоізотопне'));
    }

    public function test_service_is_found_by_a_part_of_its_code(): void
    {
        $this->assertSame(['allowed'], $this->foundIds(' 37003 '));
    }

    public function test_inactive_and_not_allowed_entries_are_left_out(): void
    {
        $this->assertSame(['allowed'], $this->foundIds('обстеження'));
        $this->assertSame([], $this->foundIds('LAB000'));
    }

    public function test_every_searched_word_has_to_match_in_any_order(): void
    {
        $this->assertSame(['allowed'], $this->foundIds('кінцівок обстеження'));
        $this->assertSame([], $this->foundIds('кінцівок інсулін'));
    }

    public function test_service_of_a_not_allowed_group_is_found(): void
    {
        $this->assertSame(['nested'], $this->foundIds('інсулін'));
    }

    public function test_blank_query_finds_nothing(): void
    {
        $this->assertSame([], $this->foundIds('   '));
    }

    /**
     * @param  string  $query
     * @return list<string>
     */
    private function foundIds(string $query): array
    {
        return array_column(ServiceSearch::search($query), 'id');
    }

    /**
     * @param  string  $id
     * @param  string  $code
     * @param  string  $name
     * @param  bool  $isActive
     * @param  bool  $isRequestAllowed
     * @return array<string, mixed>
     */
    private function service(string $id, string $code, string $name, bool $isActive = true, bool $isRequestAllowed = true): array
    {
        return [
            'id' => $id,
            'code' => $code,
            'name' => $name,
            'category' => 'procedure',
            'is_active' => $isActive,
            'request_allowed' => $isRequestAllowed,
        ];
    }
}
