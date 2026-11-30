<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Helpdesk ticket. The category decides who handles it (see [audienceFor]):
 *  - "Manager"     -> the raiser's reporting manager (HR if they have none)
 *  - "Super Admin" -> Super Admins only
 *  - anything else ("HR", "IT Support", ...) -> HR Admins and Super Admins
 * Super Admins can see every ticket.
 */
class Ticket extends Model
{
    public const AUDIENCE_MANAGER = 'manager';

    public const AUDIENCE_SUPER_ADMIN = 'super_admin';

    public const AUDIENCE_HR = 'hr';

    public const TRANSITIONS = [
        'open' => ['assigned', 'in_progress', 'waiting_for_employee', 'resolved', 'closed'],
        'assigned' => ['in_progress', 'waiting_for_employee', 'resolved', 'closed'],
        'in_progress' => ['waiting_for_employee', 'resolved', 'closed'],
        'waiting_for_employee' => ['in_progress', 'resolved', 'closed'],
        'resolved' => ['closed', 'in_progress'],
        'closed' => [],
    ];

    protected $fillable = [
        'ticket_number', 'staff_id', 'category_id', 'subject', 'description',
        'priority', 'status', 'assigned_to',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TicketComment::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(TicketStatusHistory::class);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Who a category name routes to. */
    public static function audienceFor(?string $categoryName): string
    {
        $name = strtolower(trim((string) $categoryName));

        return match (true) {
            str_contains($name, 'manager') => self::AUDIENCE_MANAGER,
            str_contains($name, 'super') || $name === 'admin' => self::AUDIENCE_SUPER_ADMIN,
            default => self::AUDIENCE_HR,
        };
    }

    public function audience(): string
    {
        $this->loadMissing('category');

        return self::audienceFor($this->category?->name);
    }

    /** @return Collection<int, int> category ids that route to [$audience]. */
    private static function categoryIds(string $audience): Collection
    {
        return TicketCategory::all(['id', 'name'])
            ->filter(fn ($c) => self::audienceFor($c->name) === $audience)
            ->pluck('id')
            ->values();
    }

    /** User id of the raiser's manager, or null when they have none with a login. */
    public function managerUserId(): ?int
    {
        $this->loadMissing('staff.manager');

        return $this->staff?->manager?->user_id;
    }

    /** @return Collection<int, int> users who should act on (and hear about) this ticket. */
    public function handlerIds(): Collection
    {
        $byRole = fn (array $roles) => User::whereHas('roles', fn ($q) => $q->whereIn('name', $roles))->pluck('id');
        $managerId = $this->managerUserId();

        $ids = match ($this->audience()) {
            self::AUDIENCE_SUPER_ADMIN => $byRole(['Super Admin']),
            self::AUDIENCE_MANAGER => $managerId ? collect([$managerId]) : $byRole(['HR Admin', 'Super Admin']),
            default => $byRole(['HR Admin', 'Super Admin']),
        };

        return $ids->push($this->assigned_to)
            ->filter()
            ->reject(fn ($id) => $id === $this->staff?->user_id)
            ->unique()
            ->values();
    }

    /** Can [$user] reply as support and move the ticket through its statuses? */
    public function isHandledBy(User $user): bool
    {
        if ($this->staff_id === $user->staff?->id) {
            return false;
        }

        return $user->hasRole('Super Admin') || $this->handlerIds()->contains($user->id);
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->staff_id === $user->staff?->id || $this->isHandledBy($user);
    }

    /** Tickets [$user] raised, is assigned to, or handles by role. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole('Super Admin')) {
            return $query;
        }

        $staffId = $user->staff?->id;
        $isHr = $user->hasRole('HR Admin');
        $managerCats = self::categoryIds(self::AUDIENCE_MANAGER)->all();
        $routedCats = self::categoryIds(self::AUDIENCE_MANAGER)
            ->merge(self::categoryIds(self::AUDIENCE_SUPER_ADMIN))
            ->all();

        return $query->where(function (Builder $q) use ($user, $staffId, $isHr, $managerCats, $routedCats) {
            $q->where('staff_id', $staffId ?? -1)->orWhere('assigned_to', $user->id);

            if ($staffId !== null && $managerCats !== []) {
                // Manager: "Manager" tickets from their direct reports.
                $q->orWhere(fn (Builder $m) => $m
                    ->whereIn('category_id', $managerCats)
                    ->whereHas('staff', fn ($s) => $s->where('manager_id', $staffId)));
            }

            if ($isHr) {
                // HR: everything not meant for a manager or the Super Admin ...
                $q->orWhere(fn (Builder $h) => $h
                    ->whereNull('category_id')
                    ->orWhereNotIn('category_id', $routedCats ?: [-1]));
                // ... plus "Manager" tickets from people without a manager login.
                if ($managerCats !== []) {
                    $q->orWhere(fn (Builder $h) => $h
                        ->whereIn('category_id', $managerCats)
                        ->whereHas('staff', fn ($s) => $s
                            ->whereNull('manager_id')
                            ->orWhereHas('manager', fn ($m) => $m->whereNull('user_id'))));
                }
            }
        });
    }
}
