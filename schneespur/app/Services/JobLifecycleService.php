<?php

namespace App\Services;

use App\Enums\LifecyclePoint;
use App\Services\ObjectVisibility;
use Carbon\CarbonInterface;
use App\Enums\WeatherMoment;
use App\Events\JobCompleted;
use App\Events\JobStarted;
use App\Events\Shift\ShiftBreakEnded;
use App\Events\Shift\ShiftBreakStarted;
use App\Events\Shift\WorkShiftEnded;
use App\Events\Shift\WorkShiftStarted;
use App\Exceptions\JobLifecycleException;
use App\Models\CustomerObject;
use App\Models\Job;
use App\Models\Setting;
use App\Models\ShiftBreak;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WeatherSnapshot;
use App\Models\WorkShift;
use App\Services\Extension\LifecycleFieldRegistry;
use App\Support\ClientMoment;
use App\Support\LifecycleBounds;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class JobLifecycleService
{
    /** Handyuhren laufen per Mobilfunk/NTP auf Sekunden genau; mehr Vorlauf wäre ein Standort außerhalb des Einsatzes. */
    public const GPS_CLOCK_TOLERANCE_SECONDS = 60;

    /**
     * Fahrzeugpflicht laut Filter (z. B. GPS-Modul). $context: 'start' | 'manual'.
     */
    public function vehicleRequired(User $driver, string $context): bool
    {
        return (bool) app(\App\Services\Extension\FilterRegistry::class)
            ->apply('schneespur.job.vehicle_required', false, $driver, $context);
    }

    /**
     * $pressedAt: der rohe Zeitpunkt aus der Warteschlange. Hat er schon eine
     * Schicht angelegt, ist der Start eine Wiederholung und liefert sie unverändert.
     */
    public function startShift(User $user, array $extra = [], ?CarbonInterface $at = null, ?CarbonInterface $pressedAt = null): WorkShift
    {
        $shift = DB::transaction(function () use ($user, $extra, $at, $pressedAt) {
            // Noch gibt es keine Schicht zum Sperren: zwei gleiche Starts warten am Fahrer aufeinander.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($known = $this->shiftStartedBy($user, $pressedAt)) {
                return $known;
            }

            if ($this->findActiveShift($user)) {
                throw JobLifecycleException::shiftAlreadyActive();
            }

            $shift = WorkShift::create([
                'user_id' => $user->id,
                'started_at' => $at ?? now(),
                // Festgehalten wie der Preis: eine spätere Einstellung ändert keine alte Arbeitszeit.
                'paid_break_max_minutes' => max(0, (int) Setting::get('paid_break_max_minutes', 0)),
            ]);

            $this->persistLifecycleFields(LifecyclePoint::ShiftStart, $shift, $extra, $user);

            return $shift;
        });

        if ($shift->wasRecentlyCreated) {
            WorkShiftStarted::dispatch($shift, $user);
        }

        return $shift;
    }

    /**
     * $pressedAt: der rohe Zeitpunkt aus der Warteschlange. Gehört er zu einer
     * schon beendeten Schicht, ist das Ende eine Wiederholung; eine später
     * begonnene Schicht läuft weiter.
     */
    public function endShift(User $user, array $extra = [], ?CarbonInterface $at = null, ?CarbonInterface $pressedAt = null): WorkShift
    {
        [$shift, $break, $ended] = DB::transaction(function () use ($user, $extra, $at, $pressedAt) {
            $shift = $this->lockShift($user);

            if ($pressedAt !== null && (! $shift || $this->toSecond($pressedAt)->lessThanOrEqualTo($shift->started_at))) {
                if ($known = $this->endedShiftAt($user, $pressedAt)) {
                    return [$known, null, false];
                }

                if ($shift && $this->toSecond($pressedAt)->lessThan($shift->started_at)) {
                    throw JobLifecycleException::shiftEndBeforeStart();
                }
            }

            if (! $shift) {
                throw JobLifecycleException::noActiveShift();
            }

            if ($this->lockedActiveJob($user)) {
                throw JobLifecycleException::activeJobMustEndFirst();
            }

            $shift->ended_at = $this->notBefore($at, LifecycleBounds::shiftEnd($shift));
            $shift->save();

            $this->persistLifecycleFields(LifecyclePoint::ShiftEnd, $shift, $extra, $user);

            return [$shift, $this->closeOpenBreak($shift, $shift->ended_at), true];
        });

        if (! $ended) {
            return $shift;
        }

        if ($break) {
            ShiftBreakEnded::dispatch($break, $user);
        }

        WorkShiftEnded::dispatch($shift, $user);

        return $shift;
    }

    public function startJob(User $user, CustomerObject $customerObject, string $type, ?Vehicle $vehicle = null, array $extra = [], ?CarbonInterface $at = null, ?string $clientRef = null): Job
    {
        try {
            [$job, $break] = DB::transaction(function () use ($user, $customerObject, $type, $vehicle, $extra, $at, $clientRef) {
                $shift = $this->lockShift($user);

                // Vor allen Ablehnungen: ein erneut gesendeter Start ist schon erledigt.
                if ($known = $this->findJobByRef($user, $clientRef)) {
                    return [$known, null];
                }

                // Auch das Tour-Modul startet über diese Methode.
                if (! app(ObjectVisibility::class)->canSee($user, $customerObject)) {
                    throw JobLifecycleException::objectNotVisible();
                }

                if (! $shift) {
                    throw JobLifecycleException::noActiveShift();
                }

                if ($this->lockedActiveJob($user)) {
                    throw JobLifecycleException::jobAlreadyActive();
                }

                $job = Job::create([
                    'work_shift_id' => $shift->id,
                    'customer_id' => $customerObject->customer_id,
                    'customer_object_id' => $customerObject->id,
                    'user_id' => $user->id,
                    'vehicle_id' => $vehicle?->id,
                    'type' => $type,
                    'started_at' => $this->notBefore($at, LifecycleBounds::jobStart($shift)),
                    'is_manual' => false,
                    'client_ref' => $clientRef,
                ]);

                $this->persistLifecycleFields(LifecyclePoint::JobStart, $job, $extra, $user);

                // Erst jetzt: ein Modul (tour) schreibt die echte Startzeit im Lifecycle-Feld.
                app(PendingGpsPoints::class)->moveToJob($job);

                return [$job, $this->closeOpenBreak($shift, $job->started_at)];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Derselbe Start kam gleichzeitig ein zweites Mal an und war schneller.
            return $this->findJobByRef($user, $clientRef) ?? throw $e;
        }

        if (! $job->wasRecentlyCreated) {
            return $job;
        }

        if ($break) {
            ShiftBreakEnded::dispatch($break, $user);
        }

        JobStarted::dispatch($job);

        if ($customerObject->lat !== null && $customerObject->lon !== null) {
            $this->dispatchWeather($job->id, WeatherMoment::Start, (float) $customerObject->lat, (float) $customerObject->lon, $job->started_at);
        }

        return $job;
    }

    /**
     * Ohne $jobId/$clientRef endet der laufende Einsatz. Mit Angabe nur genau
     * dieser: schon beendet = unverändert zurück, unbekannt = Ablehnung.
     */
    public function endJob(User $user, ?string $notes = null, array $extra = [], ?string $internalNotes = null, ?CarbonInterface $at = null, ?int $travelToMinutes = null, ?int $travelFromMinutes = null, ?int $jobId = null, ?string $clientRef = null): Job
    {
        [$job, $ended] = DB::transaction(function () use ($notes, $internalNotes, $extra, $user, $at, $travelToMinutes, $travelFromMinutes, $jobId, $clientRef) {
            $this->lockShift($user);

            $job = $this->lockedActiveJob($user);

            if ($jobId !== null || $clientRef !== null) {
                $named = $jobId !== null
                    ? Job::where('user_id', $user->id)->lockForUpdate()->find($jobId)
                    : $this->findJobByRef($user, $clientRef);

                if (! $named) {
                    throw JobLifecycleException::jobNotFound();
                }

                if ($named->ended_at !== null) {
                    return [$named, false];
                }

                $job = $named->is($job) ? $job : null;
            }

            if (! $job) {
                throw JobLifecycleException::noActiveJob();
            }

            $job->ended_at = $at ?? now();
            // Vor JobCompleted gespeichert: ohne Cron geht die Nachweis-Mail synchron raus.
            $job->travel_to_minutes = $travelToMinutes;
            $job->travel_from_minutes = $travelFromMinutes;

            if ($notes !== null) {
                $job->notes = $notes;
            }

            if ($internalNotes !== null) {
                $job->internal_notes = $internalNotes;
            }

            $job->save();

            // Ohne Netz beendet: Bis das Ende ankam, galt der Einsatz hier als laufend und bekam
            // Punkte von danach, womöglich vom nächsten Kunden. Nur bei nachgereichtem Ende,
            // sonst kostete eine vorgehende Handyuhr die letzten Punkte.
            if ($job->ended_at->lt(now()->subMinute())) {
                app(PendingGpsPoints::class)->takeBackAfterEnd($job);
            }

            // Meist schon beim Start geschehen; hier kommt an, was gleichzeitig mit ihm eintraf.
            app(PendingGpsPoints::class)->moveToJob($job);

            $this->persistLifecycleFields(LifecyclePoint::JobEnd, $job, $extra, $user);

            $this->freezePrice($job);

            return [$job, true];
        });

        if (! $ended) {
            return $job->loadCount('gpsPoints');
        }

        // Start-Wetter nachholen: hatte das Objekt beim Start keine
        // Koordinaten, ging nie ein Abruf hinaus. Der früheste GPS-Punkt des
        // Einsatzes steht dem Startort am nächsten; das Archiv liefert das
        // Wetter zum Startzeitpunkt (spiegelbildlich zum End-Wetter unten).
        $object = $job->customerObject;
        if (($object === null || $object->lat === null || $object->lon === null)
            && ! WeatherSnapshot::where('job_id', $job->id)->where('moment', WeatherMoment::Start)->exists()) {
            $firstGps = $job->gpsPoints()->orderBy('timestamp')->first();
            if ($firstGps !== null && $firstGps->lat !== null && $firstGps->lon !== null) {
                $this->dispatchWeather($job->id, WeatherMoment::Start, (float) $firstGps->lat, (float) $firstGps->lon, $job->started_at);
            }
        }

        $lat = null;
        $lon = null;

        $latestGps = $job->gpsPoints()->latest('timestamp')->first();
        if ($latestGps !== null && $latestGps->lat !== null && $latestGps->lon !== null) {
            $lat = (float) $latestGps->lat;
            $lon = (float) $latestGps->lon;
        } else {
            $object = $job->customerObject;
            if ($object !== null && $object->lat !== null && $object->lon !== null) {
                $lat = (float) $object->lat;
                $lon = (float) $object->lon;
            }
        }

        if ($lat !== null && $lon !== null) {
            $this->dispatchWeather($job->id, WeatherMoment::End, $lat, $lon, $job->ended_at);
            if (! $this->isCronActive()) {
                JobCompleted::dispatch($job, WeatherSnapshot::where('job_id', $job->id)->where('moment', WeatherMoment::End)->exists());
            }
        } else {
            JobCompleted::dispatch($job, false);
        }

        return $job->loadCount('gpsPoints');
    }

    /**
     * Das Festschreiben des Preises darf einen Einsatzabschluß nie aufhalten:
     * ein Überlauf des Betrags oder eine noch nicht migrierte Preistabelle
     * (Shared-Hosting: Dateien sind schon da, die Migration läuft erst im
     * Web-Request) ließe sonst den Fahrer nicht abschließen. Bei einem Fehler
     * bleiben die vier Preisspalten leer, der Einsatz gilt als "ohne Betrag".
     * Ein fehlgeschlagenes SELECT/UPDATE bricht weder in MySQL noch in SQLite
     * die umgebende Transaktion ab.
     */
    private function freezePrice(Job $job): void
    {
        try {
            app(\App\Services\Pricing\JobPricing::class)->freeze($job);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function createManualJob(
        User $driver,
        CustomerObject $customerObject,
        string $type,
        Carbon $startedAt,
        Carbon $endedAt,
        ?string $notes = null,
        ?Vehicle $vehicle = null,
        ?string $internalNotes = null,
        ?int $travelToMinutes = null,
        ?int $travelFromMinutes = null,
    ): Job {
        // Gilt auch für den Admin-Nachtrag: nur Objekte, die der Fahrer sieht.
        if (! app(ObjectVisibility::class)->canSee($driver, $customerObject)) {
            throw JobLifecycleException::objectNotVisible();
        }

        [$shift, $job] = DB::transaction(function () use ($driver, $customerObject, $type, $startedAt, $endedAt, $notes, $vehicle, $internalNotes, $travelToMinutes, $travelFromMinutes) {
            // Reihenfolge wie ShiftBreakEditor: erst der Fahrer, dann die Schichten, in denen eine Pause entstehen kann.
            User::whereKey($driver->id)->lockForUpdate()->first();
            WorkShift::where('user_id', $driver->id)
                ->where('started_at', '<', $endedAt)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $startedAt))
                ->lockForUpdate()
                ->pluck('id');

            $break = ShiftBreak::whereRelation('workShift', 'user_id', $driver->id)
                ->where('started_at', '<', $endedAt)
                ->where(fn ($q) => $q->whereNull('ended_at')
                    ->orWhere(fn ($q) => $q->where('ended_at', '>', $startedAt)->whereColumn('ended_at', '>', 'started_at')))
                ->orderBy('started_at')
                ->lockForUpdate()
                ->first();

            if ($break) {
                throw JobLifecycleException::manualJobDuringBreak($break);
            }

            $shift = WorkShift::create([
                'user_id' => $driver->id,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'is_manual' => true,
            ]);

            $job = Job::create([
                'work_shift_id' => $shift->id,
                'customer_id' => $customerObject->customer_id,
                'customer_object_id' => $customerObject->id,
                'user_id' => $driver->id,
                'vehicle_id' => $vehicle?->id,
                'type' => $type,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'notes' => $notes,
                'internal_notes' => $internalNotes,
                'travel_to_minutes' => $travelToMinutes,
                'travel_from_minutes' => $travelFromMinutes,
                'is_manual' => true,
            ]);

            $this->freezePrice($job);

            return [$shift, $job];
        });

        WorkShiftStarted::dispatch($shift, $driver);
        WorkShiftEnded::dispatch($shift, $driver);

        JobStarted::dispatch($job);

        if ($customerObject->lat !== null && $customerObject->lon !== null) {
            $this->dispatchWeather($job->id, WeatherMoment::Start, (float) $customerObject->lat, (float) $customerObject->lon, $job->started_at);
            $this->dispatchWeather($job->id, WeatherMoment::End, (float) $customerObject->lat, (float) $customerObject->lon, $job->ended_at);
            if (! $this->isCronActive()) {
                JobCompleted::dispatch($job, WeatherSnapshot::where('job_id', $job->id)->where('moment', WeatherMoment::End)->exists());
            }
        } else {
            JobCompleted::dispatch($job, false);
        }

        return $job;
    }

    /**
     * Startet eine Pause. Ein Zeitpunkt aus der Warteschlange gilt für die
     * Schicht, in die er fällt, auch wenn sie beendet ist, egal wie alt er ist. Folgte auf ihn schon
     * ein Einsatz, eine Pause oder das Schichtende, endet die Pause dort.
     * Ein Start in einer vorhandenen Pause liefert diese unverändert.
     */
    public function startBreak(User $user, ?CarbonInterface $at = null): ShiftBreak
    {
        $break = DB::transaction(function () use ($user, $at) {
            $shift = $this->lockShift($user, $at) ?? throw JobLifecycleException::noActiveShift();
            $moment = $this->toSecond($at);

            // Gemeldeter und begrenzter Zeitpunkt: auch eine verschobene Pause wird wiedererkannt.
            if ($existing = $this->breakAt($shift, $moment)) {
                return $existing;
            }

            $start = LifecycleBounds::breakStart($shift, $moment);

            if ($existing = $this->breakAt($shift, $start)) {
                return $existing;
            }

            $runningJob = $shift->jobs()->whereNull('ended_at')->lockForUpdate()->first();

            if ($runningJob && ($at === null || $runningJob->started_at->lessThan($start))) {
                throw JobLifecycleException::breakDuringJob();
            }

            return $shift->breaks()->create([
                'started_at' => $start,
                'ended_at' => $this->nextBoundary($shift, $start),
            ]);
        });

        if ($break->wasRecentlyCreated) {
            ShiftBreakStarted::dispatch($break, $user);

            if ($break->ended_at !== null) {
                ShiftBreakEnded::dispatch($break, $user);
            }
        }

        return $break;
    }

    /**
     * Beendet die offene Pause. Liegt der Zeitpunkt in einer automatisch
     * geschlossenen Pause, endet sie dort. Sonst ändert sich nichts (null).
     */
    public function endBreak(User $user, ?CarbonInterface $at = null): ?ShiftBreak
    {
        $break = DB::transaction(function () use ($user, $at) {
            $shift = $this->lockShift($user, $at);

            if (! $shift) {
                return null;
            }

            $moment = $this->toSecond($at);
            $earlier = $shift->breaks()->reorder('started_at', 'desc')->where('started_at', '<=', $moment)->lockForUpdate()->first();

            // Der Moment gehört zu einer beendeten Pause, nicht zu einer späteren offenen.
            if ($earlier?->ended_at !== null && $moment->lessThanOrEqualTo($earlier->ended_at)) {
                // Kürzen nur, wo der Server das Ende gesetzt hat: eine selbst
                // beendete Pause kann der Fahrer nicht nachträglich verkürzen.
                if ($moment->equalTo($earlier->ended_at)
                    || ! $this->nextBoundary($shift, $earlier->started_at)?->equalTo($earlier->ended_at)) {
                    return null;
                }

                $earlier->update(['ended_at' => $moment]);

                return $earlier;
            }

            return $this->closeOpenBreak($shift, $moment);
        });

        if ($break) {
            ShiftBreakEnded::dispatch($break, $user);
        }

        return $break;
    }

    public function findActiveBreak(User $user): ?ShiftBreak
    {
        return ShiftBreak::whereNull('ended_at')
            ->whereHas('workShift', fn ($q) => $q->where('user_id', $user->id)->whereNull('ended_at'))
            ->first();
    }

    public function findActiveJob(User $user): ?Job
    {
        return $this->activeJobs($user)->first();
    }

    /**
     * Der Einsatz, zu dem ein Standort nach seinem eigenen Zeitpunkt gehört —
     * Handys liefern Punkte aus Funklöchern verspätet nach. Null: lag in keinem
     * Einsatz und wird nicht gespeichert. Nachträge zählen nicht, während ihnen
     * war kein Einsatz offen.
     */
    public function findJobAt(User $user, int $timestamp, ?Job $activeJob): ?Job
    {
        $begin = $activeJob?->started_at->getTimestamp();

        if ($begin !== null && $timestamp >= $begin) {
            return $activeJob;
        }

        // Beendete Einsätze enthalten nie einen Zeitpunkt in der Zukunft.
        $moment = $timestamp > 0 && $timestamp <= now()->getTimestamp() ? Carbon::createFromTimestampUTC($timestamp) : null;

        $finished = $moment === null ? null : Job::where('user_id', $user->id)
            ->where('is_manual', false)
            ->where('started_at', '<=', $moment)
            ->where('ended_at', '>=', $moment)
            ->latest('started_at')
            ->first();

        // Geht die Handyuhr etwas nach, liegt der erste Punkt knapp vor dem Beginn.
        return $finished ?? ($begin !== null && $timestamp >= $begin - self::GPS_CLOCK_TOLERANCE_SECONDS ? $activeJob : null);
    }

    public function findActiveShift(User $user): ?WorkShift
    {
        return WorkShift::where('user_id', $user->id)
            ->whereNull('ended_at')
            ->first();
    }

    private function activeJobs(User $user): Builder
    {
        return Job::where('user_id', $user->id)
            ->whereNull('ended_at')
            ->whereHas('workShift', fn ($q) => $q->whereNull('ended_at'));
    }

    /**
     * Nach der Schichtsperre auch Einsätze und Pausen gesperrt lesen: in einer
     * äußeren Transaktion (Modul „tour“) liefert MySQL sonst den alten Stand.
     */
    private function lockedActiveJob(User $user): ?Job
    {
        return $this->activeJobs($user)->lockForUpdate()->first();
    }

    /**
     * Schicht, die ein Start zu diesem Zeitpunkt schon angelegt hat: sie beginnt
     * in derselben Sekunde, oder genau am Ende der Schicht, in der er liegt
     * (dorthin verschiebt ihn LifecycleBounds::shiftStart). Ohne diese Folgeschicht
     * ist es ein echter Start bei nachgehender Geräteuhr.
     */
    private function shiftStartedBy(User $user, ?CarbonInterface $pressedAt): ?WorkShift
    {
        if ($pressedAt === null) {
            return null;
        }

        $moment = $this->toSecond($pressedAt);
        $shifts = fn () => WorkShift::where('user_id', $user->id)->where('is_manual', false);

        return $shifts()->where('started_at', $moment)->first()
            ?? $shifts()->whereIn('started_at', $shifts()
                ->where('started_at', '<', $moment)
                ->where('ended_at', '>', $moment)
                ->select('ended_at'))
                ->first();
    }

    /** Beendete echte Schicht, in die der Zeitpunkt fällt (Ende eingeschlossen). */
    private function endedShiftAt(User $user, CarbonInterface $moment): ?WorkShift
    {
        $moment = $this->toSecond($moment);

        return WorkShift::where('user_id', $user->id)
            ->where('is_manual', false)
            ->where('started_at', '<=', $moment)
            ->where('ended_at', '>=', $moment)
            ->orderByDesc('started_at')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Sperrt die Schicht, damit gleichzeitige Aktionen des Fahrers nacheinander laufen.
     * Mit $at: die echte Schicht, in die der Zeitpunkt fällt, egal wie alt er
     * ist. Fällt er in keine, gilt die laufende, aber nicht für alte Einträge.
     */
    private function lockShift(User $user, ?CarbonInterface $at = null): ?WorkShift
    {
        $shift = $at === null ? null : WorkShift::where('user_id', $user->id)
            ->where('is_manual', false)
            ->where('started_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $this->toSecond($at)))
            ->orderByDesc('started_at')
            ->lockForUpdate()
            ->first();

        if ($shift || ($at !== null && ClientMoment::isTooOld($at))) {
            return $shift;
        }

        return WorkShift::where('user_id', $user->id)->whereNull('ended_at')->lockForUpdate()->first();
    }

    private function findJobByRef(User $user, ?string $clientRef): ?Job
    {
        return $clientRef === null ? null : Job::where('user_id', $user->id)->where('client_ref', $clientRef)->lockForUpdate()->first();
    }

    /** Die Datenbank kennt nur ganze Sekunden; Vergleiche mit gespeicherten Zeiten müssen das auch. */
    private function toSecond(?CarbonInterface $at): Carbon
    {
        return Carbon::instance($at ?? now())->startOfSecond();
    }

    /** Die Grenze aus dem Controller stammt von vor der Sperre, deshalb hier noch einmal. */
    private function notBefore(?CarbonInterface $at, CarbonInterface $bound): CarbonInterface
    {
        return $at === null ? now() : $at->max($bound);
    }

    /** Pause, in die der Zeitpunkt fällt: Beginn eingeschlossen (auch bei Dauer 0), Ende nicht. */
    private function breakAt(WorkShift $shift, CarbonInterface $moment): ?ShiftBreak
    {
        return $shift->breaks()
            ->where('started_at', '<=', $moment)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $moment)->orWhere('started_at', $moment))
            ->lockForUpdate()
            ->first();
    }

    /** Was nach dem Pausenbeginn zuerst kam und die Pause beendet: Einsatz, nächste Pause oder Schichtende. */
    private function nextBoundary(WorkShift $shift, CarbonInterface $start): ?CarbonInterface
    {
        $job = Job::where('user_id', $shift->user_id)
            ->where('started_at', '>=', $start)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->lockForUpdate()
            ->min('started_at');
        $break = $shift->breaks()->reorder()->where('started_at', '>', $start)->lockForUpdate()->min('started_at');

        return collect([$job, $break, $shift->ended_at])->filter()->map(fn ($time) => Carbon::parse($time))->min();
    }

    private function closeOpenBreak(WorkShift $shift, CarbonInterface $at): ?ShiftBreak
    {
        $break = $shift->breaks()->whereNull('ended_at')->lockForUpdate()->first();
        $break?->update(['ended_at' => $break->started_at->max($at)]);

        return $break;
    }

    /**
     * Runs LifecycleFieldRegistry::persist() and translates a critical
     * handler's failure into the lifecycle's own error vocabulary.
     *
     * The registry rethrows the handler's raw exception unchanged when the
     * contribution is marked `critical` — that is correct at the registry's
     * layer, but a raw \RuntimeException reaching a driver controller falls
     * through its `catch (JobLifecycleException $e)` block straight into
     * Laravel's exception handler (an unhandled 500, no flash, form lost).
     * Wrapping it here, once, gives every lifecycle transition the same
     * flash-message path the other JobLifecycleException cases already use,
     * without LifecycleFieldRegistry having to know about this exception
     * type. A JobLifecycleException raised inside a handler is passed
     * through unchanged so its own message is not replaced by the generic
     * one.
     */
    private function persistLifecycleFields(LifecyclePoint $point, Model $entity, array $extra, User $user): void
    {
        try {
            app(LifecycleFieldRegistry::class)->persist($point, $entity, $extra, $user);
        } catch (JobLifecycleException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw JobLifecycleException::criticalFieldFailed($e);
        }
    }

    private function dispatchWeather(int $jobId, WeatherMoment $moment, float $lat, float $lon, ?Carbon $at = null): void
    {
        // Warteschlange oder sofort — die Entscheidung trifft der
        // WeatherDispatcher, damit der Wiederholen-Knopf im Admin dieselbe
        // trifft. Der Rückgabewert interessiert hier nicht: Wetter blockiert
        // keinen Einsatz.
        app(Weather\WeatherDispatcher::class)->dispatch($jobId, $moment, $lat, $lon, $at);
    }

    private function isCronActive(): bool
    {
        return app(Weather\WeatherDispatcher::class)->isCronActive();
    }
}
