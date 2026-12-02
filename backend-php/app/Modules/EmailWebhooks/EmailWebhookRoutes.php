<?php

declare(strict_types=1);

namespace App\Modules\EmailWebhooks;

use App\Core\Env;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class EmailWebhookRoutes
{
    /**
     * The secret comes from "Authorization: Bearer <secret>". A ?token= query parameter (Node
     * behaviour) is accepted only with BREVO_WEBHOOK_ALLOW_QUERY_TOKEN=true, because URLs are
     * written to proxy and access logs (audit SEC-08).
     */
    private static function token(?string $authorization,mixed $query): string
    {
        if($authorization!==null && preg_match('/^Bearer\s+(.+)$/i',$authorization,$m)===1)return trim($m[1]);
        return (Env::get('BREVO_WEBHOOK_ALLOW_QUERY_TOKEN')===true && is_string($query))?$query:'';
    }

    public static function router(): Router
    {
        $router=new Router();
        $router->post('/brevo',static function(Req $req){
            $secret=Env::get('BREVO_WEBHOOK_SECRET');
            if(!$secret)return Res::json(['message'=>'Not found.'],404);
            $given=self::token($req->header('authorization'),$req->query['token']??null);
            if(!hash_equals((string)$secret,$given))return Res::json(['message'=>'Invalid webhook token.'],401);
            $body=$req->body;
            $items=is_array($body)?$body:[$body];
            $events=array_values(array_filter($items,static fn($event)=>is_array($event)||$event instanceof \ArrayAccess||$event instanceof \stdClass));
            return Res::json(['received'=>count($events),'updated'=>EmailWebhookService::apply($events)]);
        });
        return $router;
    }
}
