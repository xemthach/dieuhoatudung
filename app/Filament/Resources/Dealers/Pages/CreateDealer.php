<?php

namespace App\Filament\Resources\Dealers\Pages;

use App\Filament\Resources\Dealers\DealerResource;
use App\Models\Dealer;
use App\Services\Dealer\DealerCodeGenerator;
use App\Services\Dealer\DealerMediaService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateDealer extends CreateRecord
{
    protected static string $resource = DealerResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->can('dealer.create'), 403);
        $generator = app(DealerCodeGenerator::class);
        $generated = $generator->isGeneratedPreview((string) ($data['code'] ?? ''), $data['_code_signature'] ?? null);
        if (filled($data['code'] ?? null) && ! $generated) {
            $generator->authorizeManual();
        }
        $logoMode = $this->data['_logo_mode'] ?? null;
        unset($data['_code_signature'], $data['_logo_signature'], $data['_cover_signature'], $data['_logo_mode'], $data['_cover_choice']);
        $data['is_active'] = false;
        $media = app(DealerMediaService::class);
        $data = $media->prepare($data, $logoMode);
        $generatedLogo = $media->generatedInitialsLogoPath($data['logo'] ?? null);

        try {
            return DB::transaction(function () use ($data, $generated, $generatedLogo, $media): Dealer {
                $dealer = new Dealer($data);
                if ($generated) {
                    $dealer->withGeneratedCode();
                }
                if (filled($data['slug'] ?? null) && ($data['slug'] === ($this->data['_slug_auto_source'] ?? null))) {
                    $dealer->withGeneratedSlug();
                }
                $dealer->save();

                return $dealer;
            });
        } catch (\Throwable $error) {
            $media->cleanupGeneratedInitialsLogo($generatedLogo);
            throw $error;
        }
    }

    protected function getRedirectUrl(): string
    {
        return DealerResource::getUrl('edit', ['record' => $this->record]);
    }
}
