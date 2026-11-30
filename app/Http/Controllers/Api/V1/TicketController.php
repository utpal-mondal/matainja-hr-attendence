<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketRequest;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Support\ApiResponder;
use App\Support\ReferenceCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketController extends Controller
{
    public function categories(): JsonResponse
    {
        return ApiResponder::success(ReferenceCache::get('ticket_categories', fn () => TicketCategory::all()), 'Ticket categories retrieved');
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Ticket::with(['category', 'staff', 'assignee:id,name', 'comments.user:id,name'])
            ->visibleTo($user)
            ->latest();

        if ($request->query('box') === 'inbox') {
            $query->where('staff_id', '!=', $user->staff?->id ?? -1);
        } elseif ($request->query('box') === 'mine') {
            $query->where('staff_id', $user->staff?->id ?? -1);
        }

        foreach (['status', 'priority', 'category_id'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $value);
            }
        }

        $tickets = $query->paginate(20);

        return ApiResponder::success(
            TicketResource::collection($tickets)->resolve(),
            'Tickets retrieved'
        );
    }

    public function store(StoreTicketRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $ticket = DB::transaction(function () use ($validated, $request) {
            $ticket = Ticket::create([
                'ticket_number' => 'TKT-'.now()->format('Ymd').'-'.str_pad((string) (Ticket::max('id') + 1), 5, '0', STR_PAD_LEFT),
                'staff_id' => $request->user()->staff->id,
                'category_id' => $validated['category_id'] ?? null,
                'subject' => $validated['subject'],
                'description' => $validated['description'],
                'priority' => $validated['priority'] ?? 'medium',
            ]);

            $ticket->statusHistories()->create([
                'from_status' => null,
                'to_status' => 'open',
                'changed_by' => $request->user()->id,
            ]);

            return $ticket;
        });

        return ApiResponder::success(new TicketResource($ticket->load(['category', 'staff', 'comments.user:id,name'])), 'Ticket created', 201);
    }

    public function show(Request $request, Ticket $ticket): JsonResponse
    {
        if ($denied = $this->authorizeAccess($request, $ticket)) {
            return $denied;
        }

        return ApiResponder::success(
            new TicketResource($ticket->load(['category', 'staff', 'assignee', 'comments.user', 'statusHistories.changer'])),
            'Ticket retrieved'
        );
    }

    public function comment(Request $request, Ticket $ticket): JsonResponse
    {
        if ($denied = $this->authorizeAccess($request, $ticket)) {
            return $denied;
        }

        if ($ticket->status === 'closed') {
            return ApiResponder::error('This ticket is closed.', 409);
        }

        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:5000'],
        ]);

        $comment = $ticket->comments()->create([
            'user_id' => $request->user()->id,
            'comment' => $validated['comment'],
        ]);

        // A reply moves the ticket along: support picking up a new ticket, or
        // the employee answering a question support asked.
        $isRaiser = $ticket->staff_id === $request->user()->staff?->id;
        if (! $isRaiser && $ticket->status === 'open') {
            $this->transition($ticket, 'in_progress', $request, 'Replied');
        } elseif ($isRaiser && $ticket->status === 'waiting_for_employee') {
            $this->transition($ticket, 'in_progress', $request, 'Employee replied');
        }

        return ApiResponder::success($comment->load('user:id,name'), 'Comment added', 201);
    }

    public function assign(Request $request, Ticket $ticket): JsonResponse
    {
        if ($denied = $this->authorizeHandler($request, $ticket)) {
            return $denied;
        }

        $validated = $request->validate([
            'assigned_to' => ['required', 'exists:users,id'],
        ]);

        if ($ticket->status !== 'assigned' && $ticket->canTransitionTo('assigned')) {
            $this->transition($ticket, 'assigned', $request, 'Assigned to agent');
        }
        $ticket->update(['assigned_to' => $validated['assigned_to']]);

        return ApiResponder::success(new TicketResource($ticket->fresh()->load('assignee')), 'Ticket assigned');
    }

    public function changeStatus(Request $request, Ticket $ticket): JsonResponse
    {
        if ($denied = $this->authorizeHandler($request, $ticket)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', 'in:assigned,in_progress,waiting_for_employee,resolved'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $ticket->canTransitionTo($validated['status'])) {
            return ApiResponder::error(
                "Cannot transition from {$ticket->status} to {$validated['status']}.",
                409
            );
        }

        $this->transition($ticket, $validated['status'], $request, $validated['reason'] ?? null);

        return ApiResponder::success(new TicketResource($ticket->fresh()), 'Status updated');
    }

    public function close(Request $request, Ticket $ticket): JsonResponse
    {
        // The raiser can close their own ticket; otherwise only its handlers.
        if ($denied = $this->authorizeAccess($request, $ticket)) {
            return $denied;
        }

        if (! $ticket->canTransitionTo('closed')) {
            return ApiResponder::error('This ticket cannot be closed from its current state.', 409);
        }

        $this->transition($ticket, 'closed', $request, $request->input('reason'));

        return ApiResponder::success(new TicketResource($ticket->fresh()), 'Ticket closed');
    }

    private function transition(Ticket $ticket, string $to, Request $request, ?string $reason): void
    {
        DB::transaction(function () use ($ticket, $to, $request, $reason) {
            $from = $ticket->status;
            $ticket->update(['status' => $to]);
            $ticket->statusHistories()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $request->user()->id,
                'reason' => $reason,
            ]);
        });
    }

    /** Raiser, assignee, or whoever the ticket's category routes to. */
    private function authorizeAccess(Request $request, Ticket $ticket): ?JsonResponse
    {
        return $ticket->isVisibleTo($request->user()) ? null : ApiResponder::error('Not found.', 404);
    }

    /** Only the people the ticket is routed to (not the raiser). */
    private function authorizeHandler(Request $request, Ticket $ticket): ?JsonResponse
    {
        $user = $request->user();
        if ($ticket->isHandledBy($user)) {
            return null;
        }

        return $ticket->isVisibleTo($user)
            ? ApiResponder::error('Only the team handling this ticket can do that.', 403)
            : ApiResponder::error('Not found.', 404);
    }
}
