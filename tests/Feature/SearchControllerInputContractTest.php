<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchControllerInputContractTest extends TestCase
{
    use RefreshDatabase;
    public function test_search_page_handles_missing_empty_whitespace_array_and_nested_array_queries(): void
    {
        foreach ([[], ['q' => ''], ['q' => '   '], ['q' => ['term' => 'máy lạnh']], ['q' => [['máy lạnh']]]] as $query) {
            $this->get(route('search.index', $query))->assertOk();
        }
    }

    public function test_search_page_normalizes_vietnamese_query_and_limits_long_input(): void
    {
        $this->get(route('search.index', ['q' => 'máy lạnh']))->assertOk()->assertSee('Tìm kiếm: máy lạnh');
        $this->get(route('search.index', ['q' => str_repeat('máy lạnh ', 30)]))->assertOk();
    }

    public function test_suggest_handles_invalid_query_types_without_500(): void
    {
        foreach ([[], ['q' => ''], ['q' => '   '], ['q' => ['term' => 'máy lạnh']], ['q' => [['máy lạnh']]]] as $query) {
            $this->getJson(route('search.suggest', $query))->assertOk()->assertJson(['data' => []]);
        }
    }

    public function test_suggest_accepts_valid_query_and_rejects_overlong_query(): void
    {
        $this->getJson(route('search.suggest', ['q' => 'máy lạnh']))->assertOk()->assertJsonStructure(['data']);
        $this->getJson(route('search.suggest', ['q' => str_repeat('máy lạnh ', 30)]))
            ->assertStatus(400)->assertJson(['data' => [], 'error' => 'Từ khóa quá dài']);
    }
}
