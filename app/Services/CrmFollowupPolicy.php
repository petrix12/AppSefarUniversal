<?php

namespace App\Services;

use App\Models\{Setting,User};
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CrmFollowupPolicy
{
    public const INFO='info@sefaruniversal.com';

    public function get(): array
    {
        $defaults=['events'=>['email','form','quote'],'interested_emails'=>config('communications.followup_interested',[]),'email_interested'=>true,'due_days'=>0];
        $stored=Schema::hasTable('settings')?json_decode((string)Setting::get('communications.followup_policy',''),true):null;
        return is_array($stored)?array_replace($defaults,$stored):$defaults;
    }

    public function addresses(string $input): array
    {
        $addresses=[];
        foreach (preg_split('/[\r\n,;]+/u',$input,-1,PREG_SPLIT_NO_EMPTY) as $part) {
            $part=trim($part);if ($part==='') continue;if (preg_match('/<([^<>]+)>/u',$part,$match)) $part=trim($match[1]);
            $email=mb_strtolower($part);
            if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['interested_emails'=>'Revisa las direcciones de los interesados. Usa un correo por línea o sepáralos con comas.']);
            $addresses[$email]=$email;
            if (count($addresses)>100) throw ValidationException::withMessages(['interested_emails'=>'Selecciona como máximo 100 direcciones de interesados.']);
        }
        return array_values($addresses);
    }

    public function internalUser(string $email): ?User
    {
        $users=User::whereRaw('LOWER(TRIM(email)) = ?',[$email])->limit(2)->get();
        // Never notify a represented account or guess an internal identity shared with one.
        return $users->count()===1 && $users->first()->roles()->exists() && !$users->first()->hasRole('Cliente')?$users->first():null;
    }

    public function interested(User $user): bool
    {
        return !$user->hasRole('Cliente') && $user->roles()->exists() && in_array(mb_strtolower(trim($user->email)),array_merge([self::INFO],$this->get()['interested_emails']),true);
    }
}
