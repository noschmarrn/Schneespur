<?php

namespace Tests\Feature;

use App\Exceptions\JobLifecycleException;
use App\Services\ObjectVisibility;
use Tests\TestCase;

/**
 * Modulvertrag (Moduldoku 28-OBJECT-VISIBILITY.md): ein Singleton, und die
 * Ausnahme, die Module beim Start fangen müssen, ist übersetzt.
 */
class ObjectVisibilityContractTest extends TestCase
{
    public function test_service_is_resolvable_and_singleton(): void
    {
        $this->assertSame(app(ObjectVisibility::class), app(ObjectVisibility::class));
    }

    public function test_exception_message_is_translated(): void
    {
        app()->setLocale('en');
        $this->assertSame(__('job.object_not_visible'), JobLifecycleException::objectNotVisible()->getMessage());
        $this->assertNotSame('job.object_not_visible', JobLifecycleException::objectNotVisible()->getMessage());
    }

    /** Module erkennen die Ausnahme am Code, nicht am übersetzten Text (Review Plan 3). */
    public function test_exception_carries_a_stable_code(): void
    {
        $this->assertSame(JobLifecycleException::OBJECT_NOT_VISIBLE, JobLifecycleException::objectNotVisible()->getCode());
        $this->assertNotSame(0, JobLifecycleException::OBJECT_NOT_VISIBLE);
    }
}
