<?php
namespace App\Services;
use App\Models\{CommunicationMailAccount, CrmQuote};
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Schema;
class SellerMailAccountService
{
    public function transport(CommunicationMailAccount $account)
    {
        if (filled($account->google_refresh_token)) {
            return new \App\Mail\Transports\GoogleMailTransport($account);
        }
        $transport = app(MailManager::class)->build(['transport'=>'smtp','scheme'=>$account->encryption==='ssl'?'smtps':'smtp',
            'host'=>$account->smtp_host,'port'=>$account->smtp_port,'username'=>$account->username,'password'=>$account->password,
            'timeout'=>30,'require_tls'=>true])->getSymfonyTransport();
        if (method_exists($transport,'setRequireTls')) $transport->setRequireTls(true);
        return $transport;
    }
    public function forQuote(CrmQuote $quote): ?CommunicationMailAccount
    {
        if (!Schema::hasTable('communication_mail_accounts')) return null;
        $ownerId=$quote->client?->owner_id ?: $quote->lead?->user_id;
        $account=$ownerId ? CommunicationMailAccount::where('user_id',$ownerId)->first() : null;
        return $account?->ready() ? $account : null;
    }
    public function mailer(?CommunicationMailAccount $account=null, bool $ses=false, bool $test=false)
    {
        $mailer=app(MailManager::class)->build(['transport'=>'app-mail','seller_account_id'=>$account?->id,
            'provider_override'=>$ses?'ses':null,'is_test'=>$test]);
        $from=$account?->email ?: ($ses?app(AppMailSettings::class)->ses()['from_email']:config('mail.from.address'));
        $name=$account?->display_name ?: config('mail.from.name','Sefar Universal');
        $mailer->alwaysFrom($from,$name);
        return $mailer;
    }
}
