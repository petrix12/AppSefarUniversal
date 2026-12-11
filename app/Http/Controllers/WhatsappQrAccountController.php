<?php

namespace App\Http\Controllers;

use App\Models\WhatsappQrAccount;
use App\Services\{CommunicationAccess, WhatsappQrGateway};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WhatsappQrAccountController extends Controller
{
    private function authorizeAdministrator(Request $request): void
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        abort_unless(Schema::hasTable('whatsapp_qr_accounts'),503,'Aplica la migración de números QR antes de abrir esta pantalla.');
    }

    public function overview(Request $request,WhatsappQrGateway $gateway)
    {
        $this->authorizeAdministrator($request);
        return response()->view('communications.whatsapp-qr',['accounts'=>WhatsappQrAccount::orderBy('label')->get(),'ready'=>$gateway->ready()])
            ->header('Cache-Control','private, no-store');
    }

    public function store(Request $request)
    {
        $this->authorizeAdministrator($request);
        $data=$request->validate(['label'=>['required','string','max:80']]);
        if (trim($data['label'])==='') throw ValidationException::withMessages(['label'=>'Escribe un nombre para identificar este número.']);
        WhatsappQrAccount::create(['uuid'=>(string)Str::uuid(),'label'=>trim($data['label']),'created_by'=>$request->user()->id]);
        return redirect()->route('communications.whatsapp-qr')->with('success','Número preparado. Inicia la vinculación cuando tengas el teléfono.');
    }

    public function state(Request $request,int $qrAccount,WhatsappQrGateway $gateway)
    {
        $this->authorizeAdministrator($request);
        $account=WhatsappQrAccount::findOrFail($qrAccount);
        if (!$account->enabled || !$gateway->ready()) return response()->json(['status'=>$account->status,'qr_data_url'=>null,'phone'=>null])->header('Cache-Control','private, no-store');
        try { $state=$gateway->request($account,'GET'); }
        catch (\Throwable $exception) { return response()->json(['status'=>'unavailable','qr_data_url'=>null,'phone'=>null],503)->header('Cache-Control','private, no-store'); }
        $status=in_array($state['status']??null,['disconnected','connecting','qr','connected','logged_out','identity_mismatch'],true)?$state['status']:'unavailable';
        $phone=is_string($state['phone']??null) && preg_match('/^\+?[0-9]{5,20}$/D',$state['phone'])?$state['phone']:null;
        $accepted=DB::transaction(function () use ($account,$status,$phone) {
            $current=WhatsappQrAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (!$current->enabled) return false;
            if ($status==='identity_mismatch' || ($phone && $current->phone && preg_replace('/\D/','',$current->phone)!==preg_replace('/\D/','',$phone))) {
                $current->update(['enabled'=>false,'status'=>'identity_mismatch']);
                return false;
            }
            $current->update(['status'=>$status,'phone'=>$phone ?: $current->phone]);
            return true;
        });
        if (!$accepted) {
            if ($account->fresh()->status==='identity_mismatch') {
                try { $gateway->request($account,'POST','/pause'); } catch (\Throwable $exception) { /* Local sending stays disabled. */ }
            }
            return response()->json(['status'=>$account->fresh()->status,'qr_data_url'=>null,'phone'=>null])->header('Cache-Control','private, no-store');
        }
        $qr=$state['qr_data_url']??null;
        if ($status!=='qr' || !is_string($qr) || strlen($qr)>256_000 || !preg_match('/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/D',$qr)) $qr=null;
        return response()->json(['status'=>$status,'qr_data_url'=>$qr,'phone'=>$phone])->header('Cache-Control','private, no-store');
    }

    public function action(Request $request,int $qrAccount,WhatsappQrGateway $gateway)
    {
        $this->authorizeAdministrator($request);
        $data=$request->validate(['action'=>['required','in:start,pause,logout']]);
        $confirmed=DB::transaction(function () use ($qrAccount,$data,$gateway) {
            $account=WhatsappQrAccount::whereKey($qrAccount)->lockForUpdate()->firstOrFail();
            $account->update(['enabled'=>false,'status'=>match($data['action']){'start'=>'connecting','pause'=>'pause_pending','logout'=>'logout_pending'}]);
            try { $gateway->request($account,'POST','/'.$data['action']); }
            catch (\Throwable $exception) { return false; }
            $account->update(['enabled'=>$data['action']==='start','status'=>match($data['action']){'start'=>'connecting','pause'=>'disconnected','logout'=>'logged_out'}]);
            return true;
        });
        if (!$confirmed) {
            throw ValidationException::withMessages(['connection'=>$data['action']==='start'?'El puente QR no confirmó el inicio. Revisa su configuración.':'La App detuvo los envíos de este número. El puente todavía no confirmó la desconexión.']);
        }
        return redirect()->route('communications.whatsapp-qr')->with('success',match($data['action']){
            'start'=>'Vinculación iniciada. Abre el estado y escanea el QR desde el teléfono correspondiente.',
            'pause'=>'Número pausado. Puedes reanudarlo conservando su sesión.',
            'logout'=>'Sesión cerrada. Para volver a conectar este número tendrás que vincularlo de nuevo.',
        });
    }
}
