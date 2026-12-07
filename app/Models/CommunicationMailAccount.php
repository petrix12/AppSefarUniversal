<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CommunicationMailAccount extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['password', 'tested_fingerprint'];
    protected $casts = ['password' => 'encrypted', 'enabled' => 'boolean', 'tested_at' => 'datetime'];
    public function user() { return $this->belongsTo(User::class); }
    public function fingerprint(): string { return hash('sha256', json_encode($this->only(['email','display_name','smtp_host','smtp_port','encryption','username','password']), JSON_THROW_ON_ERROR)); }
    public function ready(): bool { return $this->enabled && $this->tested_at && $this->tested_fingerprint && $this->user
        && !$this->user->hasRole('Cliente') && strcasecmp($this->email,$this->user->email)===0 && hash_equals($this->tested_fingerprint, $this->fingerprint()); }
}
