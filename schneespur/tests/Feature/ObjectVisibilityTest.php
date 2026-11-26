<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerObject;
use App\Models\Setting;
use App\Models\User;
use App\Services\DriverAnonymizationService;
use App\Services\ObjectVisibility;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Die eine Regel, wer welches Objekt sieht. Jede Liste und jeder Startweg
 * fragt diesen Dienst — auch Module.
 */
class ObjectVisibilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    private int $n = 0;

    private function driver(array $attributes = []): User
    {
        $u = User::create(['name' => 'Fahrer', 'email' => 'vis'.(++$this->n).'@test.local', 'password' => Hash::make('x')]);
        $u->role = UserRole::Driver;
        foreach ($attributes as $k => $v) {
            $u->{$k} = $v;
        }
        $u->save();

        return $u->fresh();
    }

    private function object(?Customer $c = null): CustomerObject
    {
        $c ??= Customer::create(['name' => 'Kunde '.(++$this->n)]);

        return CustomerObject::create(['customer_id' => $c->id, 'name' => 'Objekt '.(++$this->n), 'notify_recipients' => 'customer']);
    }

    private function enable(): void
    {
        Setting::set(ObjectVisibility::SETTING, '1');
    }

    private function vis(): ObjectVisibility
    {
        return app(ObjectVisibility::class);
    }

    public function test_disabled_sees_everything(): void
    {
        $d = $this->driver();
        $o = $this->object();

        $this->assertFalse($this->vis()->isEnabled());
        $this->assertNull($this->vis()->visibleObjectIds($d));
        $this->assertTrue($this->vis()->canSee($d, $o));
    }

    public function test_enabled_without_assignment_sees_nothing(): void
    {
        $this->enable();
        $d = $this->driver();
        $o = $this->object();

        $this->assertSame([], $this->vis()->visibleObjectIds($d));
        $this->assertFalse($this->vis()->canSee($d, $o));
    }

    public function test_enabled_with_assignment_sees_only_assigned(): void
    {
        $this->enable();
        $d = $this->driver();
        $a = $this->object();
        $b = $this->object();
        $this->vis()->assign($d, $a);

        $this->assertSame([$a->id], $this->vis()->visibleObjectIds($d));
        $this->assertTrue($this->vis()->canSee($d, $a));
        $this->assertFalse($this->vis()->canSee($d, $b));
    }

    public function test_sees_all_flag_and_admin_see_everything(): void
    {
        $this->enable();
        $foreman = $this->driver(['sees_all_objects' => true]);
        $admin = $this->driver();
        $admin->assignRole('admin');
        $o = $this->object();

        $this->assertNull($this->vis()->visibleObjectIds($foreman));
        $this->assertTrue($this->vis()->canSee($foreman, $o));
        $this->assertTrue($this->vis()->canSee($admin->fresh(), $o));
    }

    public function test_scope_customers_only_with_visible_objects(): void
    {
        $this->enable();
        $d = $this->driver();
        $c = Customer::create(['name' => 'Aldi']);
        $a = $this->object($c);
        $this->object($c);
        $this->object(); // fremder Kunde
        $this->vis()->assign($d, $a);

        $this->assertSame([$c->id], $this->vis()->scopeCustomers(Customer::query(), $d)->pluck('id')->all());
        $this->assertSame([$a->id], $this->vis()->scopeObjects(CustomerObject::query(), $d)->pluck('id')->all());
    }

    public function test_assign_is_idempotent_and_sync_replaces(): void
    {
        $d1 = $this->driver();
        $d2 = $this->driver();
        $o = $this->object();

        $this->vis()->assign($d1, $o);
        $this->vis()->assign($d1, $o);
        $this->assertSame(1, DB::table('customer_object_user')->count());

        $this->vis()->syncDrivers($o, [$d2->id]);
        $this->assertSame([$d2->id], $o->drivers()->pluck('users.id')->all());

        $this->vis()->unassign($d2, $o);
        $this->assertSame(0, DB::table('customer_object_user')->count());
    }

    public function test_deleting_object_or_anonymizing_driver_removes_assignments(): void
    {
        $d = $this->driver();
        $a = $this->object();
        $b = $this->object();
        $this->vis()->assign($d, $a);
        $this->vis()->assign($d, $b);

        $a->delete();
        $this->assertSame(1, DB::table('customer_object_user')->count());

        app(DriverAnonymizationService::class)->anonymize($d, 'Test');
        $this->assertSame(0, DB::table('customer_object_user')->count());
    }
}
