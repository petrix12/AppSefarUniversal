<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\{CommunicationAccess, CommunicationChannelAccounts};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, Schema};

class CommunicationChannelAccountController extends Controller
{
    public function overview(Request $request, CommunicationChannelAccounts $accounts)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        abort_unless(Schema::hasTable('communication_threads'),503,'Aplica la migración de comunicaciones.');
        return response()->view('communications.channel-accounts',['accounts'=>$accounts->forUser($request->user())])
            ->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, string $account, CommunicationChannelAccounts $accounts)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        abort_unless(Schema::hasTable('settings'),503,'Aplica la migración de configuración.');
        abort_unless($accounts->forUser($request->user())->has($account),404);
        $data=$request->validate(['label'=>['required','string','max:80']]);
        $label=trim($data['label']);
        if ($label==='') throw \Illuminate\Validation\ValidationException::withMessages(['label'=>'Escribe un nombre para esta cuenta.']);
        Setting::set('communications.channel_label.'.$account,Crypt::encryptString($label));
        return redirect()->route('communications.channel-accounts')->with('success','Nombre de la cuenta actualizado.');
    }
}
