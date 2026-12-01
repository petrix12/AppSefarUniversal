<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class QuoteMoney
{
    public static function cents(string|int|float $amount): int
    {
        $value=(string)$amount;
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$value)) {
            throw ValidationException::withMessages(['installment_amount'=>'Indique un importe válido con un máximo de dos decimales.']);
        }
        [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
        return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }

    public static function decimal(int $cents): string
    {
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }
}
