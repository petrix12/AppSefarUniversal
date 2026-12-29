<?php
namespace App\Services;
use App\Exceptions\CommunicationMailboxConnectionException;
use App\Models\Setting;
use Illuminate\Support\Facades\{Crypt,Schema};

class CommunicationMailbox
{
    public function settings(): array
    {
        $settings=config('communications.imap',[]);
        if (Schema::hasTable('settings')) {
            foreach (['host','port','username','folder'] as $key) $settings[$key]=Setting::get('communications.imap_'.$key,$settings[$key]??null);
            $encrypted=Setting::get('communications.imap_password');
            if ($encrypted) { try { $settings['password']=Crypt::decryptString($encrypted); } catch (\Throwable) { $settings['password']=null; } }
        }
        return $settings;
    }
    public function ready(): bool
    {
        $c=$this->settings();
        return ($this->useSecureGmailClient($c) || extension_loaded('imap'))
            && filled($c['host']??null) && filled($c['username']??null) && filled($c['password']??null);
    }
    public function sync(): int
    {
        if (!$this->ready()) return 0;
        $c=$this->settings();
        if ($this->useSecureGmailClient($c)) return app(SecureCommunicationMailbox::class)->sync($c);
        $connection=$this->connect($c);
        try {
            $info=imap_status($connection,'{'.$c['host'].':'.(int)$c['port'].'/imap/ssl}'.$c['folder'],SA_UIDVALIDITY);
            if (!$info) throw new \RuntimeException('La carpeta de respuestas no está disponible.');
            $cursor='communications.imap_cursor.'.hash('sha256',$c['host'].'|'.$c['username'].'|'.$c['folder'].'|'.($info->uidvalidity??''));
            $last=(int)Setting::get($cursor,0);
            $criteria=$last>0?'UID '.($last+1).':*':'SINCE "'.now()->subDays((int)$c['lookback_days'])->format('d-M-Y').'"';
            $uids=imap_search($connection,$criteria,SE_UID) ?: [];
            sort($uids,SORT_NUMERIC); $imported=0;
            foreach (array_slice(array_filter($uids,fn ($uid)=>$uid>$last),0,(int)$c['limit']) as $uid) {
                $overview=imap_fetch_overview($connection,(string)$uid,FT_UID)[0]??null;
                if ($overview) {
                    $raw=imap_fetchheader($connection,$uid,FT_UID);
                    $header=imap_rfc822_parse_headers($raw);
                    $from=$header->from[0]??null;
                    if ($from) {
                        $structure=imap_fetchstructure($connection,$uid,FT_UID);
                        $body=$structure?$this->body($connection,$uid,$structure):'';
                        $fields=['from'=>($from->mailbox??'').'@'.($from->host??''),'message_id'=>filled($header->message_id??null)?$header->message_id:('imap-'.$info->uidvalidity.'-'.$uid.'-'.hash('sha256',$c['host'].'|'.$c['username'].'|'.$c['folder']).'@sefar.local'),
                            'subject'=>iconv_mime_decode($header->subject??'',ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8') ?: ($header->subject??''),
                            'body'=>$body,'in_reply_to'=>$header->in_reply_to??'','references'=>$header->references??'',
                            'has_attachments'=>$structure?$this->hasAttachments($structure):false,'content_unavailable'=>blank($body)];
                        if (!empty($overview->udate)) $fields['received_at']=\Illuminate\Support\Carbon::createFromTimestampUTC($overview->udate);
                        foreach (['Auto-Submitted'=>'auto_submitted','Precedence'=>'precedence'] as $name=>$key) {
                            if (preg_match('/^'.preg_quote($name,'/').':([^\r\n]*(?:\r?\n[ \t]+[^\r\n]*)*)/mi',$raw,$match)) $fields[$key]=trim(preg_replace('/\s+/',' ',$match[1]));
                        }
                        if (app(CommunicationInboundEmail::class)->record($fields)?->wasRecentlyCreated) $imported++;
                    }
                }
                Setting::set($cursor,(string)$uid);
            }
            Setting::set('communications.imap_last_sync',now()->toIso8601String());
            Setting::set('communications.imap_last_error_at','');
            return $imported;
        } finally { imap_close($connection); imap_errors(); imap_alerts(); }
    }
    public function testConnection(): void
    {
        $c=$this->settings();
        if (blank($c['host']??null)) throw new CommunicationMailboxConnectionException('missing_host');
        if (blank($c['username']??null)) throw new CommunicationMailboxConnectionException('missing_username');
        if (blank($c['password']??null)) throw new CommunicationMailboxConnectionException('missing_password');
        if ($this->useSecureGmailClient($c)) {
            app(SecureCommunicationMailbox::class)->testConnection($c);
            Setting::set('communications.imap_tested_at',now()->toIso8601String());
            return;
        }
        if (!extension_loaded('imap')) throw new CommunicationMailboxConnectionException('missing_extension');
        $connection=$this->connect($c);
        imap_close($connection); imap_errors(); imap_alerts();
        Setting::set('communications.imap_tested_at',now()->toIso8601String());
    }
    private function connect(array $c)
    {
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D',$c['host']) || !preg_match('/^[^{}\r\n]+$/D',$c['folder'])) throw new CommunicationMailboxConnectionException('invalid_settings');
        imap_timeout(IMAP_OPENTIMEOUT,15); imap_timeout(IMAP_READTIMEOUT,20);
        imap_errors(); imap_alerts();
        $connection=@imap_open('{'.$c['host'].':'.(int)$c['port'].'/imap/ssl}'.$c['folder'],$c['username'],$c['password'],OP_READONLY,1);
        if (!$connection) {
            $errors=array_merge(imap_errors() ?: [],imap_alerts() ?: []);
            throw CommunicationMailboxConnectionException::fromImapErrors($errors);
        }
        return $connection;
    }
    private function useSecureGmailClient(array $settings): bool
    {
        return strcasecmp((string)($settings['host']??''),'imap.gmail.com')===0
            && class_exists(\DirectoryTree\ImapEngine\Mailbox::class);
    }
    private function body($connection,int $uid,object $part,string $number=''): string
    {
        if (strtolower($part->disposition??'')==='attachment') return '';
        if (($part->type??0)===1) {
            $html='';
            foreach ($part->parts??[] as $index=>$child) {
                $body=$this->body($connection,$uid,$child,$number===''?(string)($index+1):$number.'.'.($index+1));
                if (!$body) continue;
                if (strtoupper($child->subtype??'')==='PLAIN' || ($child->type??0)===1) return $body;
                $html=$body;
            }
            return $html;
        }
        if (($part->type??0)!==0 || ($part->bytes??0)>200000) return '';
        $text=$number===''?imap_body($connection,$uid,FT_UID|FT_PEEK):imap_fetchbody($connection,$uid,$number,FT_UID|FT_PEEK);
        $text=match((int)($part->encoding??0)){3=>base64_decode($text,true) ?: '',4=>quoted_printable_decode($text),default=>$text};
        foreach ($part->parameters??[] as $parameter) if (strtolower($parameter->attribute??'')==='charset' && strtoupper($parameter->value)!=='UTF-8') {
            $text=@iconv($parameter->value,'UTF-8//IGNORE',$text) ?: $text;
        }
        if (strtoupper($part->subtype??'')==='HTML') $text=html_entity_decode(strip_tags(preg_replace('~<(?:br\s*/?|/p|/div)>~i',"\n",$text)),ENT_QUOTES|ENT_HTML5,'UTF-8');
        return mb_substr(mb_convert_encoding($text,'UTF-8','UTF-8'),0,20000);
    }
    private function hasAttachments(object $part): bool
    {
        if (strtolower($part->disposition??'')==='attachment' || ($part->type??0)>1) return true;
        foreach ($part->parts??[] as $child) if ($this->hasAttachments($child)) return true;
        return false;
    }
}
