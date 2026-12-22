<?php
namespace Woocan\Core;

class Context
{
    static $baseContext = [];
    static $context = [];
    static $baseCidMap = []; //cid => base_cid

    /* 根协程id */
    static function getBaseCid()
    {
        if (IS_ENABLE_CO) {
            $cid = \co::getCid();
            if (isset(self::$baseCidMap[$cid])) {
                return self::$baseCidMap[$cid];
            }
            return -1;
        } else {
            return 0;
        }
    }

    static function getCid()
    {
        return IS_ENABLE_CO ? \co::getCid() : 0;
    }

    /* ----------------------基于单个请求的协程组上下文----------------------- */

    static function baseCoInit($httpRequest, $httpResponse, $fd, $request_type)
    {
        if (IS_ENABLE_CO) {
            defer(function() {
                self::destroy();
            });
        } else {
            //非协程时所有请求共用cid 0，需清空上个请求的数据
            self::$context = self::$baseContext = [];
        }

        $cid = self::getCid();
        self::$baseCidMap[$cid] = $cid;

        self::baseCoSet('_http_request', $httpRequest);
        self::baseCoSet('_http_response', $httpResponse);
        self::baseCoSet('_fd', $fd);
        self::baseCoSet('_request_type', $request_type);
        self::baseCoSet('_request_time', time());
    }

    static function baseCoGet($key)
    {
        $cid = self::getBaseCid();
        if (isset(self::$baseContext[$cid]) && isset(self::$baseContext[$cid][$key])) {
            return self::$baseContext[$cid][$key];
        }
        return null;
    }

    static function baseCoSet($key, $value)
    {
        $cid = self::getBaseCid();
        if (!isset(self::$baseContext[$cid])) {
            self::$baseContext[$cid] = [];
        }
        self::$baseContext[$cid][$key] = $value;
    }

    /**
     * 尝试清理根协程上下文，当协程组内还有协程未结束时不清理，由最后结束的协程清理
     */
    static function baseCoDestroy()
    {
        $cid = self::getBaseCid();
        unset(self::$baseCidMap[self::getCid()]);

        //确认根协程和子孙协程都已结束
        foreach (self::$baseCidMap as $baseCid) {
            if ($baseCid == $cid) return;
        }
        unset(self::$baseContext[$cid]);
    }

    /*----------------------------基于单协程的上下文-------------------------*/
    
    static function get($key)
    {
        $cid = self::getCid();
        if (isset(self::$context[$cid]) && isset(self::$context[$cid][$key])) {
            return self::$context[$cid][$key];
        }
        return null;
    }
    
    static function set($key, $value)
    {
        $cid = self::getCid();
        if (!isset(self::$context[$cid])) {
            self::$context[$cid] = [];
        }
        self::$context[$cid][$key] = $value;
    }

    /* 销毁当前协程上下文 */
    static function destroy()
    {
        unset(self::$context[self::getCid()]);

        //尝试清理根协程
        self::baseCoDestroy();
    }

    /* 创建协程 */
    static function createCo($func)
    {
        if (IS_ENABLE_CO) {
            $baseCid = self::getBaseCid();
            return go(function() use ($func, $baseCid) {
                //go会立即执行子协程，须在其内部登记
                self::$baseCidMap[self::getCid()] = $baseCid;
                try{
                    //子进程清理
                    defer(function() {
                        self::destroy();
                    });
                    //子进程执行
                    $func();
                }catch(\Throwable $e) {
                    Log::exception('exception', $e);
                }
            });
        } else {
            $func();
        }
    }

    /**
     *  sleep 
     * 参数：$second, float
     */
    static function sleep($second)
    {
        if (IS_ENABLE_CO) {
            \Co::sleep($second);
        } else {
            usleep($second * 1000000);
        }
    }
}