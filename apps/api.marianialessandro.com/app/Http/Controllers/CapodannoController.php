<?php

namespace App\Http\Controllers;

use App\Models\CapodannoGuest;
use App\Support\CapodannoGuestList;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CapodannoController extends Controller
{
    public function __construct(private CapodannoGuestList $guestList) {}

    public function index(): JsonResponse
    {
        $guests = CapodannoGuest::query()->with(['issuer:id,name', 'validator:id,name'])->orderBy('name')->orderBy('id')->get();

        return response()->json(['guests' => $guests]);
    }

    public function store(Request $request): JsonResponse
    {
        $guest = $this->guestList->normalize($request->input('name'), $request->input('email'));
        $inserted = CapodannoGuest::query()->insertOrIgnore($guest + ['added_by' => $request->user()->id, 'added_at' => now()]);

        return response()->json(['added' => $inserted], $inserted ? 201 : 200);
    }

    public function updateGuestEmail(Request $request, string $guestId): Response
    {
        try {
            DB::transaction(function () use ($request, $guestId) {
                $guest = CapodannoGuest::query()->lockForUpdate()->findOrFail($guestId);
                $fields = $this->guestList->normalize($guest->name, $request->input('email'));
                $guest->forceFill(Arr::only($fields, ['email', 'identity_key']))->save();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Esiste già un invitato con questo nome e indirizzo email.');
        }

        return response()->noContent();
    }

    public function deleteGuest(Request $request, string $guestId): Response
    {
        DB::transaction(function () use ($request, $guestId) {
            $guest = CapodannoGuest::withTrashed()->lockForUpdate()->findOrFail($guestId);

            if (! $guest->trashed()) {
                $guest->forceFill(['identity_key' => null, 'deleted_by' => $request->user()->id])->save();
                $guest->delete();
            }
        }, 3);

        return response()->noContent();
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate(['csv' => ['required', 'file', 'max:1024'], 'confirm' => ['sometimes', 'boolean']]);
        $rows = collect($this->guestList->preview($request->file('csv')));

        if (! $request->boolean('confirm')) {
            return response()->json(['rows' => $rows->map(fn (array $row) => Arr::except($row, 'identity_key'))]);
        }

        $now = now();
        $by = $request->user()->id;
        $records = $rows->where('status', 'ready')->map(fn (array $row) => Arr::only($row, ['name', 'email', 'surname', 'identity_key']) + ['added_by' => $by, 'added_at' => $now]);
        $inserted = DB::transaction(fn () => $records->chunk(100)->sum(fn ($chunk) => CapodannoGuest::query()->insertOrIgnore($chunk->values()->all())), 3);

        return response()->json([
            'added' => $inserted,
            'duplicates' => $rows->count() - $rows->where('status', 'invalid')->count() - $inserted,
            'invalid' => $rows->where('status', 'invalid')->count(),
        ]);
    }

    public function issue(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000', 'list', Rule::exists('capodanno_guests', 'id')->withoutTrashed()],
            'ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $ids = collect($input['ids'])->sort()->values();
        $now = now();
        $by = $request->user()->id;

        $issued = DB::transaction(fn () => $ids->sum(fn (int $id) => CapodannoGuest::query()->whereKey($id)->whereNull('issued_at')->update([
            'ticket_code' => Str::random(40),
            'issued_at' => $now,
            'issued_by' => $by,
        ])), 3);

        return response()->json(['issued' => $issued]);
    }

    public function revoke(Request $request): Response
    {
        $code = $this->validatedTicketCode($request);

        DB::transaction(function () use ($request, $code) {
            $guest = $this->findTicket($code, lock: true);

            if ($guest->revoked_at === null) {
                $guest->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id])->save();
            }
        }, 3);

        return response()->noContent();
    }

    public function deleteTicket(Request $request): Response
    {
        $code = $this->validatedTicketCode($request);

        DB::transaction(function () use ($request, $code) {
            $guest = $this->findTicket($code, lock: true);

            DB::table('capodanno_ticket_history')->insert([
                'guest_id' => $guest->id,
                'issued_at' => $guest->getRawOriginal('issued_at'),
                'issued_by' => $guest->issued_by,
                'revoked_at' => $guest->getRawOriginal('revoked_at'),
                'revoked_by' => $guest->revoked_by,
                'checked_in_at' => $guest->getRawOriginal('checked_in_at'),
                'checked_in_by' => $guest->checked_in_by,
                'deleted_at' => now(),
                'deleted_by' => $request->user()->id,
            ]);

            $guest->forceFill([
                'ticket_code' => null,
                'issued_at' => null,
                'issued_by' => null,
                'revoked_at' => null,
                'revoked_by' => null,
                'checked_in_at' => null,
                'checked_in_by' => null,
            ])->save();
        }, 3);

        return response()->noContent();
    }

    public function ticket(Request $request): JsonResponse
    {
        $code = $this->validatedTicketCode($request);

        if ($request->isMethod('POST')) {
            [$guest, $changed] = DB::transaction(function () use ($request, $code) {
                $guest = $this->findTicket($code, lock: true);
                $changed = $guest->revoked_at === null && $guest->checked_in_at === null;

                if ($changed) {
                    $guest->forceFill(['checked_in_at' => now(), 'checked_in_by' => $request->user()->id])->save();
                }

                return [$guest, $changed];
            }, 3);
        } else {
            $guest = $this->findTicket($code);
            $changed = false;
        }

        return response()->json([
            'name' => $guest->name,
            'checked_in_at' => $guest->checked_in_at?->toISOString(),
            'validator' => $guest->validator?->name,
            'checked_in_now' => $changed,
            'revoked_at' => $guest->revoked_at?->toISOString(),
        ]);
    }

    private function validatedTicketCode(Request $request): string
    {
        return $request->validate(['code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{40}\z/']])['code'];
    }

    private function findTicket(string $code, bool $lock = false): CapodannoGuest
    {
        $query = CapodannoGuest::query()->where('ticket_code', $code);
        $guest = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if(! $guest || $guest->ticket_code !== $code, 404, 'Biglietto non trovato.');

        return $guest;
    }
}
