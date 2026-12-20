<?php

namespace App\Filament\Resources\Faqs\Pages;

use App\Filament\Resources\Faqs\FaqResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateFaq extends CreateRecord
{
    protected static string $resource = FaqResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $raw = $this->form->getRawState();
        $json = trim((string) ($raw['provenance_json'] ?? ''));
        if ($json !== '') {
            $decoded = json_decode($json, true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages(['provenance_json' => 'Provenance phải là JSON object.']);
            }
            $data['provenance'] = $decoded;
        }

        $evidence = $data['evidence'] ?? [];
        if (! is_array($evidence)) {
            $evidence = [];
        }
        $sources = array_values(array_filter(
            is_array($evidence['sources'] ?? null) ? $evidence['sources'] : [],
            fn ($row) => is_array($row) && (filled($row['url'] ?? null) || filled($row['label'] ?? null))
        ));
        $data['evidence'] = [
            'verified' => (bool) ($evidence['verified'] ?? false),
            'sources' => $sources,
        ];
        unset($data['status'], $data['reviewed_by'], $data['reviewed_at'], $data['published_at']);
        $data['source_type'] = $data['source_type'] ?? 'editorial';

        return $data;
    }
}
