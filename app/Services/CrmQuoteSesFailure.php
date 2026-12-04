<?php

namespace App\Services;

use App\Models\CrmQuoteDelivery;

class CrmQuoteSesFailure
{
    public function permissionDenied(CrmQuoteDelivery $delivery): bool
    {
        $log=$delivery->mailLog;
        return $log && $log->provider==='ses' && $log->status==='failed'
            && in_array($log->error_code,['AccessDenied','AccessDeniedException'],true)
            && blank($log->provider_message_id) && !$log->accepted_at && !$log->delivered_at
            && !$log->bounced_at && !$log->complained_at;
    }

    public function description(CrmQuoteDelivery $delivery): string
    {
        if ($this->permissionDenied($delivery)) return 'Rechazado por permisos de Amazon SES. Revise ses:SendEmail, ses:SendRawEmail y el remitente autorizado.';
        return 'Resultado de envío sin confirmar. Compruebe el historial con el proveedor antes de repetirlo.';
    }
}
