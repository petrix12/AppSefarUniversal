<?php

namespace App\Http\Responses;

use App\Support\ClientLoginRedirect;
use Laravel\Fortify\Http\Responses\TwoFactorLoginResponse;

class ClientTwoFactorLoginResponse extends TwoFactorLoginResponse
{
    public function toResponse($request)
    {
        return ClientLoginRedirect::response($request) ?? parent::toResponse($request);
    }
}
