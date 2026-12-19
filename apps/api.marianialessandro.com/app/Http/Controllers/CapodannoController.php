<?php

namespace App\Http\Controllers;

use App\Models\CapodannoGuest;
use App\Support\CapodannoGuestList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
        $guest = $this->guestList->normalize($request->input('name'), $request->input('phone'));
        $inserted = CapodannoGuest::query()->insertOrIgnore($guest + ['added_by' => $request->user()->id, 'added_at' => now()]);

        return response()->json(['added' => $inserted], $inserted ? 201 : 200);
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
        $records = $rows->where('status', 'ready')->map(fn (array $row) => Arr::only($row, ['name', 'phone', 'identity_key']) + ['added_by' => $by, 'added_at' => $now]);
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
            'ids' => ['required', 'array', 'min:1', 'max:1000', 'list', 'exists:capodanno_guests,id'],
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

    public function ticket(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{40}\z/']]);
        $guest = CapodannoGuest::query()->where('ticket_code', $input['code'])->first();
        abort_if(! $guest || $guest->ticket_code !== $input['code'], 404, 'Biglietto non trovato.');

        $changed = $request->isMethod('POST') && CapodannoGuest::query()->whereKey($guest->id)->whereNull('checked_in_at')->update([
            'checked_in_at' => now(),
            'checked_in_by' => $request->user()->id,
        ]);

        $guest->refresh()->load('validator:id,name');

        return response()->json([
            'name' => $guest->name,
            'checked_in_at' => $guest->checked_in_at?->toISOString(),
            'validator' => $guest->validator?->name,
            'checked_in_now' => $changed,
        ]);
    }
}
