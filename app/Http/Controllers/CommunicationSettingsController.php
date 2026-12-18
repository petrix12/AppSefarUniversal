<?php
namespace App\Http\Controllers;
use App\Exceptions\CommunicationMailboxConnectionException;
use App\Models\{CommunicationMailAccount,Setting,CommunicationMessage};
use App\Services\{CommunicationAccess,CommunicationMailbox,CrmQuoteCommunicationAi,SellerMailAccountService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB,Schema};
use Illuminate\Validation\ValidationException;

class CommunicationSettingsController extends Controller
{
    public function settings(Request $request)
    {
        abort_unless(Schema::hasTable('communication_mail_accounts'),503,'Aplica la migración de comunicaciones.');
        $admin=app(CommunicationAccess::class)->administrator($request->user());
        $mailbox=app(CommunicationMailbox::class)->settings(); unset($mailbox['password']);
        $sharedMail=$admin?app(\App\Services\SharedCommunicationMail::class)->settings():[];unset($sharedMail['password']);
        return response()->view('communications.settings',[
            'account'=>CommunicationMailAccount::where('user_id',$request->user()->id)->first(),'isAdministrator'=>$admin,
            'googleConnected'=>filled(CommunicationMailAccount::where('user_id',$request->user()->id)->value('google_refresh_token')),
            'googleConfigured'=>app(\App\Services\GoogleMailAccountService::class)->configured(),
            'mailbox'=>$mailbox,'mailboxReady'=>app(CommunicationMailbox::class)->ready(),
            'sharedMail'=>$sharedMail,'sharedMailReady'=>$admin && app(\App\Services\SharedCommunicationMail::class)->ready(),
            'lastSync'=>\App\Models\Setting::get('communications.imap_last_sync'),
            'lastSyncError'=>\App\Models\Setting::get('communications.imap_last_error_at'),
            'summaryPrompt'=>app(CrmQuoteCommunicationAi::class)->prompt('summary'),'replyPrompt'=>app(CrmQuoteCommunicationAi::class)->prompt('reply'),
            'autoReplyEnabled'=>app(\App\Services\CommunicationAutomation::class)->enabled(),
            'autoReplySender'=>app(\App\Services\CommunicationAutomation::class)->fromApp()?'app':'responsible',
            'followupPolicy'=>$admin?app(\App\Services\CrmFollowupPolicy::class)->get():[],
        ])->header('Cache-Control','private, no-store');
    }
    public function sharedAccount(Request $request)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        abort_unless(Schema::hasTable('settings'),503,'Aplica la migración de configuración antes de conectar el buzón.');
        $action=$request->validate(['action'=>'required|in:save,test,disconnect'])['action'];
        if ($action==='disconnect') {
            Setting::set('communications.shared_enabled','0');Setting::set('communications.shared_tested_fingerprint','');
            return back()->with('success','Envíos desde el buzón compartido pausados.');
        }
        $data=$request->validate(['shared_host'=>'required|string|max:200|regex:/^[a-zA-Z0-9.-]+$/D',
            'shared_port'=>'required|integer|in:465,587,2525','shared_encryption'=>'required|in:tls,ssl',
            'shared_username'=>'required|string|max:254','shared_password'=>'nullable|string|max:1000']);
        $service=app(\App\Services\SharedCommunicationMail::class);$settings=$service->settings();$previous=$service->fingerprint($settings);
        foreach (['host','port','encryption','username'] as $key) $settings[$key]=$data['shared_'.$key];
        $settings['port']=(int)$settings['port'];
        if (filled($data['shared_password']??null)) $settings['password']=$data['shared_password'];
        if (blank($settings['password'])) throw ValidationException::withMessages(['shared_password'=>'Introduce las credenciales autorizadas del buzón compartido.']);
        DB::transaction(function () use ($settings,$previous,$service,$action,$request) {
            foreach (['host','port','encryption','username'] as $key) Setting::set('communications.shared_smtp_'.$key,(string)$settings[$key]);
            Setting::set('communications.shared_smtp_password',Crypt::encryptString($settings['password']));
            Setting::set('communications.shared_enabled','1');Setting::set('communications.shared_updated_by',(string)$request->user()->id);
            if (!hash_equals($previous,$service->fingerprint($settings)) || $action==='test') Setting::set('communications.shared_tested_fingerprint','');
        });
        if ($action==='test') {
            try {
                $testedFingerprint=$service->fingerprint();
                $test=new CommunicationMessage(['subject'=>'Prueba del buzón compartido · Sefar Universal','kind'=>'test','recipients'=>[$request->user()->email],
                    'body'=>'Esta prueba confirma el envío desde app@sefaruniversal.eu para los administradores de Sefar Universal.']);
                $sent=$service->mailer(true)->to($request->user()->email)->send(new \App\Mail\CommunicationMail($test));
                if (!$sent) throw new \RuntimeException('Prueba sin confirmar.');
                if (!hash_equals($testedFingerprint,$service->fingerprint())) throw new \RuntimeException('La configuración cambió durante la prueba.');
                Setting::set('communications.shared_tested_fingerprint',$testedFingerprint);
            } catch (\Throwable $e) {
                throw ValidationException::withMessages(['shared_mail'=>'No se pudo confirmar el envío desde app@sefaruniversal.eu. Revisa el servidor y las credenciales del buzón compartido.']);
            }
        }
        return back()->with('success',$action==='test'?'Buzón compartido probado y disponible para los administradores.':'Configuración compartida guardada. Envía una prueba para habilitar el remitente.');
    }
    public function account(Request $request)
    {
        $data=$request->validate(['display_name'=>'required|string|max:150','smtp_host'=>'required|string|max:200|regex:/^[a-zA-Z0-9.-]+$/D',
            'smtp_port'=>'required|integer|in:465,587,2525','encryption'=>'required|in:tls,ssl','username'=>'required|string|max:254',
            'password'=>'nullable|string|max:1000','action'=>'required|in:save,test,disconnect']);
        $account=CommunicationMailAccount::firstOrNew(['user_id'=>$request->user()->id]);
        if ($data['action']==='disconnect') { if ($account->exists) $account->update(['enabled'=>false,'google_refresh_token'=>null,'tested_at'=>null,'tested_fingerprint'=>null]); return back()->with('success','Cuenta de correo desconectada.'); }
        if (empty($data['password']) && !$account->exists) throw ValidationException::withMessages(['password'=>'Introduce la contraseña de aplicación o las credenciales SMTP autorizadas.']);
        $account->fill(array_intersect_key($data,array_flip(['display_name','smtp_host','smtp_port','encryption','username'])));
        $account->email=$request->user()->email; $account->enabled=true;
        if (filled($data['password']??null)) $account->password=$data['password'];
        if ($account->isDirty()) { $account->tested_at=null; $account->tested_fingerprint=null; }
        $account->save();
        if ($data['action']==='test') {
            try {
                $test=new CommunicationMessage(['subject'=>'Prueba de correo · Sefar Universal','body'=>'Este mensaje confirma la configuración de su cuenta para enviar comunicaciones con el diseño de Sefar Universal.','kind'=>'test','recipients'=>[$account->email]]);
                $sent=app(SellerMailAccountService::class)->mailer($account,false,true)->to($account->email)->send(new \App\Mail\CommunicationMail($test));
                if (!$sent) throw new \RuntimeException('Prueba sin confirmar.');
                $account->update(['tested_at'=>now(),'tested_fingerprint'=>$account->fingerprint()]);
            } catch (\Throwable $e) { throw ValidationException::withMessages(['account'=>'No se pudo confirmar el envío. Revisa el servidor y las credenciales de tu cuenta.']); }
        }
        return back()->with('success',$account->ready()?'Cuenta verificada. Los mensajes saldrán desde '.$account->email.'.':'Configuración guardada. Envía una prueba para habilitar esta cuenta.');
    }
    public function automation(Request $request)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        abort_unless(Schema::hasTable('settings'),503);
        $data=$request->validate(['summary_prompt'=>'nullable|string|max:10000','reply_prompt'=>'nullable|string|max:10000',
            'imap_host'=>'nullable|string|max:200|regex:/^[a-zA-Z0-9.-]+$/D','imap_port'=>'required|integer|in:993',
            'imap_username'=>'required|email:rfc|max:254','imap_folder'=>'required|string|max:100|regex:/^[^{}\r\n]+$/D','imap_password'=>'nullable|string|max:1000','action'=>'nullable|in:save,test']);
        foreach (['summary','reply'] as $kind) if (filled($data[$kind.'_prompt']??null)) Setting::set('communications.prompt_'.$kind,trim($data[$kind.'_prompt']));
        foreach (['host','port','username','folder'] as $field) Setting::set('communications.imap_'.$field,(string)($data['imap_'.$field]??''));
        if (filled($data['imap_password']??null)) Setting::set('communications.imap_password',Crypt::encryptString($data['imap_password']));
        Setting::set('communications.settings_updated_by',(string)$request->user()->id);
        if (($data['action']??'save')==='test') {
            try { app(CommunicationMailbox::class)->testConnection(); }
            catch (CommunicationMailboxConnectionException $e) {
                \Log::warning('No se pudo probar el buzón de comunicaciones.',['reason'=>$e->reason]);
                throw ValidationException::withMessages(['mailbox'=>$e->getMessage()]);
            }
            catch (\Throwable $e) {
                \Log::warning('Fallo inesperado al probar el buzón de comunicaciones.',['error_type'=>get_class($e)]);
                throw ValidationException::withMessages(['mailbox'=>(new CommunicationMailboxConnectionException('unknown'))->getMessage()]);
            }
            return back()->with('success','Conexión al buzón confirmada. No se importaron ni se enviaron mensajes durante esta prueba.');
        }
        return back()->with('success','Buzón y prompts de automatización actualizados.');
    }
    public function prompts(Request $request)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        $data=$request->validate(['summary_prompt'=>'sometimes|nullable|string|max:10000','reply_prompt'=>'required|string|max:10000','auto_reply_enabled'=>'required|boolean','auto_reply_sender'=>'sometimes|required|in:app,responsible']);
        $sender=$data['auto_reply_sender']??Setting::get('communications.auto_reply_sender','responsible');
        if ($data['auto_reply_enabled'] && $sender==='app' && !app(\App\Services\SharedCommunicationMail::class)->ready()) throw ValidationException::withMessages(['auto_reply_sender'=>'Prueba primero el buzón compartido app@sefaruniversal.eu desde la sección Correo compartido de la app.']);
        Setting::set('communications.prompt_reply',trim($data['reply_prompt']));
        if (filled($data['summary_prompt']??null)) Setting::set('communications.prompt_summary',trim($data['summary_prompt']));
        Setting::set('communications.auto_reply_enabled',$data['auto_reply_enabled']?'1':'0');
        Setting::set('communications.auto_reply_sender',$sender);
        Setting::set('communications.settings_updated_by',(string)$request->user()->id);
        return back()->with('success','Prompt general de Comunicaciones y autorrespuesta actualizados.');
    }
}
