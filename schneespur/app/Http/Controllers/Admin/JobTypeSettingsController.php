<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\JobTypeDefinition;
use App\Services\Extension\JobTypeRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class JobTypeSettingsController extends Controller
{
    public function index(): View
    {
        Gate::authorize('settings.view');

        return view('admin.settings.job_types', ['types' => JobTypeDefinition::ordered()->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('settings.edit');

        $name = $this->validName($request);

        DB::transaction(function () use ($name) {
            $row = JobTypeDefinition::create([
                'key' => 'pending_' . bin2hex(random_bytes(8)),
                'name' => $name,
                'is_builtin' => false,
                'is_hidden' => false,
                'sort_order' => (int) JobTypeDefinition::max('sort_order') + 10,
            ]);
            $row->update(['key' => 'custom_' . $row->id]);
        });

        return $this->done();
    }

    public function update(Request $request, JobTypeDefinition $jobType): RedirectResponse
    {
        Gate::authorize('settings.edit');
        abort_if($jobType->is_builtin, 403);

        $jobType->update(['name' => $this->validName($request, $jobType)]);

        return $this->done();
    }

    public function toggle(JobTypeDefinition $jobType): RedirectResponse
    {
        Gate::authorize('settings.edit');

        if (! $jobType->is_hidden && JobTypeDefinition::where('is_hidden', false)->count() <= 1) {
            return back()->withErrors(['types_last_visible' => __('job.types_last_visible')]);
        }

        $jobType->update(['is_hidden' => ! $jobType->is_hidden]);

        return $this->done();
    }

    public function move(Request $request, JobTypeDefinition $jobType): RedirectResponse
    {
        Gate::authorize('settings.edit');
        $direction = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];

        $rows = JobTypeDefinition::ordered()->get()->values();
        $i = $rows->search(fn ($r) => $r->id === $jobType->id);
        $j = $direction === 'up' ? $i - 1 : $i + 1;

        if (isset($rows[$j])) {
            // Reihenfolge neu durchnummerieren, damit gleiche sort_order keinen Tausch verschluckt
            $order = $rows->pluck('id')->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            DB::transaction(function () use ($order) {
                foreach ($order as $n => $id) {
                    JobTypeDefinition::whereKey($id)->update(['sort_order' => ($n + 1) * 10]);
                }
            });
        }

        return $this->done();
    }

    private function validName(Request $request, ?JobTypeDefinition $self = null): string
    {
        $name = trim($request->validate(['name' => ['required', 'string', 'max:100']])['name']);

        $taken = JobTypeDefinition::where('is_builtin', false)
            ->when($self, fn ($q) => $q->where('id', '!=', $self->id))
            ->pluck('name')
            ->contains(fn ($n) => mb_strtolower($n) === mb_strtolower($name));

        $builtin = collect(['raumen', 'streuen', 'kontrolle', 'raumen_streuen'])
            ->contains(fn ($k) => mb_strtolower(__('job.type_' . $k)) === mb_strtolower($name));

        if ($taken || $builtin) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => __('job.types_name_taken')]);
        }

        return $name;
    }

    private function done(): RedirectResponse
    {
        app(JobTypeRegistry::class)->refreshFromDatabase();

        return redirect()->route('admin.settings.job-types')->with('success', __('job.types_saved'));
    }
}
