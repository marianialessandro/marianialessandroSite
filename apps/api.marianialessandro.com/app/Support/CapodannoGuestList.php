<?php

namespace App\Support;

use App\Models\CapodannoGuest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SplTempFileObject;

class CapodannoGuestList
{
    public function normalize(mixed $name, mixed $email, ?string $surname = null): array
    {
        $inputs = Validator::make(['name' => $name, 'email' => is_string($email) ? trim($email) : $email], [
            'name' => ['bail', 'required', 'string', 'max:160'],
            'email' => ['bail', 'required', 'string', 'max:254', 'email:filter'],
        ], [
            'name.required' => 'Inserisci il nome.',
            'name.max' => 'Il nome può contenere al massimo 160 caratteri.',
            'email.required' => 'Inserisci l’indirizzo email.',
            'email.email' => 'Inserisci un indirizzo email valido.',
            'email.max' => 'L’indirizzo email è troppo lungo.',
        ])->validate();

        $name = Str::squish($inputs['name']);
        $email = $inputs['email'];

        return [
            'name' => $name,
            'email' => $email,
            'surname' => $surname !== null ? Str::squish($surname) : null,
            'identity_key' => hash('sha256', Str::lower($name)."\n".Str::lower($email)),
        ];
    }

    public function preview(UploadedFile $upload): array
    {
        $content = $upload->get();
        abort_if($content === false, 422, 'Impossibile leggere il CSV.');
        $content = Str::chopStart($content, "\xEF\xBB\xBF");
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $headerLine = explode("\n", $content, 2)[0];
        $separator = collect([',', ';', "\t"])->sortByDesc(fn (string $candidate) => count(str_getcsv($headerLine, $candidate, '"', '')))->first();
        $reader = new SplTempFileObject;
        $reader->fwrite($content);
        $reader->rewind();

        $headers = array_map(fn ($header) => $this->normalizeHeader((string) $header), $reader->fgetcsv($separator, '"', '') ?: []);
        $nameIndex = collect($headers)->search(fn (string $header) => in_array($header, ['nome', 'nome cognome', 'nome e cognome', 'nominativo', 'name'], true));
        $surnameIndex = array_search('cognome', $headers, true);
        $emailIndex = collect($headers)->search(fn (string $header) => in_array($header, ['email', 'e-mail', 'indirizzo email', 'indirizzo e-mail', 'posta elettronica'], true));
        abort_if($nameIndex === false || $emailIndex === false, 422, 'Il CSV deve contenere le colonne «nome» e «email». Puoi aggiungere la colonna «cognome».');

        $rows = new Collection;
        $number = 1;
        while (($fields = $reader->fgetcsv($separator, '"', '')) !== false) {
            $number++;
            if (! array_filter($fields, fn ($field) => trim((string) $field) !== '')) {
                continue;
            }

            abort_if($rows->count() >= 1000, 422, 'Il CSV può contenere al massimo 1000 invitati.');
            $surname = $surnameIndex === false ? '' : Str::squish((string) ($fields[$surnameIndex] ?? ''));
            $name = trim((string) ($fields[$nameIndex] ?? '').' '.$surname);
            $email = (string) ($fields[$emailIndex] ?? '');

            try {
                if (count($fields) !== count($headers)) {
                    throw ValidationException::withMessages(['csv' => 'Il numero di colonne non corrisponde all’intestazione.']);
                }
                $rows->push($this->normalize($name, $email, $surname !== '' ? $surname : null) + ['row' => $number]);
            } catch (ValidationException $exception) {
                $rows->push(['row' => $number, 'name' => $name, 'email' => $email, 'status' => 'invalid', 'message' => $exception->getMessage()]);
            }
        }

        $keys = $rows->pluck('identity_key')->filter()->unique();
        $existing = CapodannoGuest::query()->whereIn('identity_key', $keys)->pluck('identity_key')->flip()->all();

        return $rows->map(function (array $row) use (&$existing) {
            if (isset($row['identity_key'])) {
                $key = $row['identity_key'];
                $row['status'] = isset($existing[$key]) ? 'duplicate' : 'ready';
                $existing[$key] = true;
            }

            return $row;
        })->all();
    }

    private function normalizeHeader(string $header): string
    {
        return Str::lower(Str::squish(str_replace('_', ' ', $header)));
    }
}
