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
    public function normalize(mixed $name, mixed $phone, ?string $surname = null): array
    {
        $inputs = Validator::make(['name' => $name, 'phone' => $phone], [
            'name' => ['bail', 'required', 'string', 'max:160'],
            'phone' => ['bail', 'required', 'string', 'max:80', 'regex:/^\+?[0-9\s().-]+$/u'],
        ], [
            'name.required' => 'Inserisci il nome.',
            'name.max' => 'Il nome può contenere al massimo 160 caratteri.',
            'phone.required' => 'Inserisci il numero di telefono.',
            'phone.regex' => 'Il numero di telefono contiene caratteri non validi.',
            'phone.max' => 'Il numero di telefono è troppo lungo.',
        ])->validate();

        $name = Str::squish($inputs['name']);
        $phone = preg_replace('/[\s().-]/u', '', trim($inputs['phone']));

        if (! preg_match('/^\+?\d{6,15}$/D', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Il numero di telefono deve contenere da 6 a 15 cifre.']);
        }

        $phoneKey = Str::startsWith($phone, '00') ? '+'.substr($phone, 2) : $phone;
        if (preg_match('/^3\d{9}$/D', $phoneKey)) {
            $phoneKey = '+39'.$phoneKey;
        }

        return [
            'name' => $name,
            'phone' => $phone,
            'surname' => $surname !== null ? Str::squish($surname) : null,
            'identity_key' => hash('sha256', Str::lower($name)."\n".$phoneKey),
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
        $phoneIndex = collect($headers)->search(fn (string $header) => in_array($header, ['telefono', 'numero di telefono', 'numero telefono', 'cellulare', 'phone'], true));
        abort_if($nameIndex === false || $phoneIndex === false, 422, 'Il CSV deve contenere le colonne «nome» e «telefono». Puoi aggiungere la colonna «cognome».');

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
            $phone = (string) ($fields[$phoneIndex] ?? '');

            try {
                if (count($fields) !== count($headers)) {
                    throw ValidationException::withMessages(['csv' => 'Il numero di colonne non corrisponde all’intestazione.']);
                }
                $rows->push($this->normalize($name, $phone, $surname !== '' ? $surname : null) + ['row' => $number]);
            } catch (ValidationException $exception) {
                $rows->push(['row' => $number, 'name' => $name, 'phone' => $phone, 'status' => 'invalid', 'message' => $exception->getMessage()]);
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
