<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;

/**
 * ルート未登録の FormRequest を、認可と入力検証まで含めて実行するテスト用ヘルパ。
 */
trait ResolvesFormRequest
{
    /**
     * @param class-string<FormRequest> $class
     * @param array<string, mixed> $data
     * @param array<string, mixed> $routeParameters
     */
    private function resolveRequest(string $class, User $user, array $data, array $routeParameters = []): FormRequest
    {
        $request = $class::create('/', 'POST', $data);
        $route = (new Route('POST', '/', []))->bind($request);

        foreach ($routeParameters as $name => $value) {
            $route->setParameter($name, $value);
        }

        $request->setContainer($this->app)
            ->setRedirector($this->app->make(Redirector::class))
            ->setUserResolver(fn () => $user)
            ->setRouteResolver(fn () => $route);

        $request->validateResolved();

        return $request;
    }
}
