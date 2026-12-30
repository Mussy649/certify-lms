<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;

/**
 * ロールの判定を Route Model Binding より前に行う EnsureUserRole。
 * 権限のないユーザーに、403 と 404 の違いから対象の有無を推測させないルートで使う。
 *
 * AuthenticatesRequests はフレームワークの Middleware 優先順位で SubstituteBindings より前に並ぶ。
 * 認証より後に実行するため、ルートでは auth の後ろに指定する。
 */
final class EnsureUserRoleBeforeBindings extends EnsureUserRole implements AuthenticatesRequests {}
