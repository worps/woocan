<?php
/**
 * swoole_http回调类
 */
namespace Woocan\Server\Callback;

use \Woocan\Core\Request;
use \Woocan\Core\Context;

class SwooleHttp extends Base
{
    /* HTTP */
    public function onRequest($request, $response)
    {
        Context::baseCoInit($request, $response, null, Request::REQUEST_SW_HTTP);

        $query = $request->server['query_string'] ?? http_build_query($request->get ?? [], '', '&');
        $data = $request->server['request_uri'] . '?' . $query;
        $this->_handleReq($data, null);

        $response->end();
    }
}
