<?php

// Copied by ext/plans/share.sh, the same file in every extension that has it: change it there, not here.

declare(strict_types=1);

namespace Alerts;

use Closure;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Models\Server;
use stdClass;

/**
 * What the menu of a server needs to know from this extension goes along with the panel's own answer about that server (meta.extensions.<id>), so the
 * browser does not ask for it again. src/plans.ts, useSaid() reads it. Where it is missing, for whatever reason, the browser asks the extension's route.
 */
final class Along
{
    /**
     * $say gets the person and the server. It says what the route would say, asks neither the node nor anybody else, and null where only the route knows.
     *
     * @param  Closure(\Pterodactyl\Models\User, Server): ?array<string, mixed>  $say
     */
    public static function with(string $id, Closure $say): void
    {
        Event::listen(RequestHandled::class, static function (RequestHandled $handled) use ($id, $say): void {
            [$request, $answer] = [$handled->request, $handled->response];
            // Only for the panel's pages: whoever comes with a key of the API gets what the panel's documentation says.
            if ($request->route()?->getName() !== 'api:client:server.view' || ! $answer instanceof JsonResponse || $answer->getStatusCode() !== 200 || ! $request->hasSession()) {
                return;
            }
            rescue(static function () use ($id, $say, $request, $answer): void {
                [$user, $server, $body] = [$request->user(), $request->route('server'), $answer->getData()];
                if ($user === null || ! $server instanceof Server || ! $body instanceof stdClass || ($said = $say($user, $server)) === null) {
                    return;
                }
                $body->meta ??= new stdClass;
                $body->meta->extensions ??= new stdClass;
                $body->meta->extensions->{$id} = $said;
                $answer->setData($body);
            });
        });
    }
}
