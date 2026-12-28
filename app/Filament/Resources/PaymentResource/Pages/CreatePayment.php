<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Filament\Resources\PaymentResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePayment extends CreateRecord
{
    protected static string $resource = PaymentResource::class;

    /**
     * Ручная запись не вычитает бронь из суммы. Null читался бы как легаси-чекаут
     * и при оплате погасил бы всю незачтённую предоплату курса.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['deposit_credit_applied'] = 0.0;

        return $data;
    }
}
