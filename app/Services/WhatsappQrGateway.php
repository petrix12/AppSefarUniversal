<?php

namespace App\Services;

use App\Models\WhatsappQrAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsappQrGateway
{
    public function ready(): bool
    {
        return config('whatsapp_qr.enabled') && strlen((string)config('whatsapp_qr.shared_secret'))>=32;
    }

    public function request(WhatsappQrAccount $account,string $method,string $operation='',array $data=[]): array
    {
        if (!$this->ready()) throw new RuntimeException('El puente QR todavía no está habilitado.');
        $origin=rtrim((string)config('whatsapp_qr.gateway_url'),'/');
        $url=parse_url($origin);
        if (!$url || empty($url['host']) || !empty($url['user']) || !empty($url['pass']) || !empty($url['query']) || !empty($url['fragment']) || !empty($url['path'])
            || !(($url['scheme']??'')==='https' || (($url['scheme']??'')==='http' && in_array($url['host'],['127.0.0.1','localhost','[::1]'],true)))) {
            throw new RuntimeException('La dirección del puente QR no es válida.');
        }
        if (!Str::isUuid($account->uuid) || !in_array($operation,['','/start','/pause','/logout','/events','/messages'],true) || !in_array($method,['GET','POST'],true)) throw new RuntimeException('Operación QR no válida.');
        $path='/v1/accounts/'.$account->uuid.$operation;
        $body=$method==='GET'?'':json_encode($data===[]?(object)[]:$data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if ($method==='GET' && $data) $path.='?'.http_build_query($data,'','&',PHP_QUERY_RFC3986);
        $timestamp=(string)time(); $nonce=(string)Str::uuid();
        $signature=hash_hmac('sha256',$method."\n".$path."\n".$timestamp."\n".$nonce."\n".$body,(string)config('whatsapp_qr.shared_secret'));
        try {
            $response=Http::connectTimeout(3)->timeout(15)->withoutRedirecting()->withHeaders([
                'X-Sefar-Timestamp'=>$timestamp,'X-Sefar-Nonce'=>$nonce,'X-Sefar-Signature'=>$signature,'Accept'=>'application/json',
            ])->withBody($body,'application/json')->send($method,$origin.$path);
        } catch (\Throwable $exception) {
            throw new RuntimeException('No se pudo confirmar la respuesta del puente QR.');
        }
        if (!$response->successful() || strlen($response->body())>2_000_000 || !is_array($response->json())) throw new RuntimeException('El puente QR no confirmó la operación.');
        return $response->json();
    }
}
