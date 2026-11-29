<?php

namespace Tests\Feature\Extension;

use App\Models\JobTypeDefinition;
use App\Services\Extension\JobTypeRegistry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class JobTypeRegistryTableTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function registry(): JobTypeRegistry
    {
        $r = app(JobTypeRegistry::class);
        $r->refreshFromDatabase();

        return $r;
    }

    public function test_custom_row_appears_with_its_raw_name(): void
    {
        JobTypeDefinition::create(['key' => 'custom_1', 'name' => 'Gehweg schaufeln', 'sort_order' => 50]);
        $r = $this->registry();

        $this->assertSame('custom_1', last($r->values()));
        $this->assertSame('Gehweg schaufeln', $r->label('custom_1'));
    }

    public function test_hidden_type_is_valid_but_not_selectable(): void
    {
        JobTypeDefinition::where('key', 'raumen')->update(['is_hidden' => true]);
        $r = $this->registry();

        $this->assertContains('raumen', $r->values());
        $this->assertTrue($r->isHidden('raumen'));
        $this->assertNotContains('raumen', array_map(fn ($t) => $t->value, $r->selectableTypes()));
    }

    public function test_sort_order_from_table_wins(): void
    {
        JobTypeDefinition::where('key', 'kontrolle')->update(['sort_order' => 5]);

        $this->assertSame('kontrolle', $this->registry()->values()[0]);
    }

    public function test_missing_table_falls_back_to_enum(): void
    {
        Schema::drop('job_types');
        $r = app(JobTypeRegistry::class);
        $r->refreshFromDatabase();

        $this->assertSame(['raumen', 'streuen', 'kontrolle', 'raumen_streuen'], $r->values());
    }

    public function test_module_type_stays_selectable(): void
    {
        $r = $this->registry();
        $r->registerType('mod_x', 'x', 100, 'm');

        $this->assertContains('mod_x', array_map(fn ($t) => $t->value, $r->selectableTypes()));
    }
}
