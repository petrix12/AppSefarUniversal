<?php

namespace App\Http\Responses;

use App\Support\ClientLoginRedirect;
use Laravel\Fortify\Http\Responses\LoginResponse;

class ClientLoginResponse extends LoginResponse
{
    public function toResponse($request)
    {
        return ClientLoginRedirect::response($request) ?? parent::toResponse($request);
    }
}
