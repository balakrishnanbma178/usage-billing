<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use App\Support\MerchantContext;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function merchant(Request $request): MerchantContext
    {
        return $request->attributes->get(MerchantContext::class);
    }

    protected function merchantModel(Request $request): Merchant
    {
        return Merchant::findOrFail($this->merchant($request)->id);
    }
}
