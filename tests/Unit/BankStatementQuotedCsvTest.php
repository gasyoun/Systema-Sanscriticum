<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\BankStatements\PayPalCsvParser;
use App\Services\BankStatements\SberBizCsvParser;
use App\Services\BankStatements\TochkaDebitsCsvParser;
use Tests\TestCase;

class BankStatementQuotedCsvTest extends TestCase
{
    public function test_quoted_newlines_stay_inside_one_record_for_all_bank_parsers(): void
    {
        $tochka = (new TochkaDebitsCsvParser)->parse(
            "date,amount,currency,payee,description\n"
            ."2026-08-05,5000.50,RUB,ФНС,\"авансовый\nплатёж\"\n"
        );
        $this->assertCount(1, $tochka['rows']);
        $this->assertSame('5000.50', $tochka['rows'][0]['amount']);
        $this->assertSame("авансовый\nплатёж", $tochka['rows'][0]['description']);

        $sber = (new SberBizCsvParser)->parse(
            "Дата операции;Получатель;Назначение платежа;Дебет;Кредит\n"
            ."05.08.2026;ФНС России УФК;\"авансовый\nплатёж\";15 000,50;0,00\n"
        );
        $this->assertCount(1, $sber['rows']);
        $this->assertSame('15000.50', $sber['rows'][0]['amount']);
        $this->assertSame("авансовый\nплатёж", $sber['rows'][0]['description']);

        $paypal = (new PayPalCsvParser)->parse(
            "Date,Name,Type,Status,Currency,Gross,Item Title\n"
            ."8/21/2026,Хостинг Netlify,Payment,Completed,EUR,-12.99,\"Подписка\nхостинг\"\n"
        );
        $this->assertCount(1, $paypal['rows']);
        $this->assertSame('12.99', $paypal['rows'][0]['amount']);
        $this->assertSame("Подписка\nхостинг", $paypal['rows'][0]['description']);
    }
}
