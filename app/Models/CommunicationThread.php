<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CommunicationThread extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['last_message_at' => 'datetime'];
    public function client() { return $this->belongsTo(User::class, 'client_id'); }
    public function lead() { return $this->belongsTo(Lead::class); }
    public function messages() { return $this->hasMany(CommunicationMessage::class, 'thread_id'); }
    public function latestMessage() { return $this->hasOne(CommunicationMessage::class, 'thread_id')->latestOfMany(); }
    public function latestIncoming() { return $this->hasOne(CommunicationMessage::class,'thread_id')->ofMany(['id'=>'max'],fn ($q)=>$q->where('direction','in')->where('status','!=','deleted')->where(fn ($q)=>$q->whereNull('classification')->orWhere('classification','!=','automatic'))); }
    public function latestQuoteReply()
    {
        return $this->hasOne(CommunicationMessage::class, 'thread_id')->ofMany(['id' => 'max'], function ($query) {
            $query->where('direction', 'in')->whereNotNull('quote_id')->where('status', '!=', 'deleted');
        });
    }
}
