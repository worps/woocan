<?php
/**
 * Created by PhpStorm.
 * User: LHT
 * Date: 2020/5/15
 * Time: 15:52
 */

namespace Woocan\Connector;

use \Woocan\Core\Context;

class Redis extends Base
{
    private $instance;
    private $config;
    // 连接池在取出连接时会更新 lastActiveTime，这里单独记录实际命令的完成时间。
    private $lastCommandTime;
    private $idlePingInterval;

	private $defaultOptions = [
        \Redis::OPT_SERIALIZER  => \Redis::SERIALIZER_NONE,
        \Redis::OPT_SCAN        => \Redis::SCAN_RETRY
    ];

    /**
     * @param $config
     * @return \Redis
     * 注意事项：
     *  1.pconnect第三个参数timeout表示连接被闲置多久后自动断开，而不是创建连接的超时时间
     *  2.pconnect调用后可能会复用连接，不一定会重建。因此每次都要重新指定db
     *  3.综上，pconnect问题较多，暂不启用
     *  解决：
     *  $redis->pconnect('127.0.0.1', 6379, 2.5, 'x'); // x is sent as persistent_id and would be another connection than the three before.
     */
    function __construct($config)
    {
        $this->config = $config;
        $this->idlePingInterval = max(1, (int)($config['idle_ping_interval'] ?? 60));
        $this->_connect();
    }

    private function _connect()
    {
        $redis = new \Redis();
        //不能使用pconnet，否则将不会创建新连接而是复用之前的连接，导致连接池无效
        if (!$redis->connect($this->config['host'], $this->config['port'], 2)) {
            throw new \RedisException('Redis connect failed');
        }
        //连接参数
        $options = $this->config['options'] ?? $this->defaultOptions;
        foreach ($options as $key => $val) {
            $redis->setOption($key, $val);
        }
        $this->_auth($redis);
        if (!$redis->select($this->config['db'])) {
            throw new \RedisException('Redis select failed');
        }
        $this->instance = $redis;
        $this->lastCommandTime = time();
    }

    /**
     * 认证，配置优先级：user + password > password
     *  user + password: Redis 6 ACL 认证（兼容旧配置）
     *  password: 仅密码认证（兼容旧配置）
     */
    private function _auth(\Redis $redis)
    {
        if (isset($this->config['password']) && $this->config['password'] !== '') {
            $credentials = isset($this->config['user']) && $this->config['user'] !== ''
                ? [$this->config['user'], $this->config['password']]
                : $this->config['password'];
        } else {
            return;
        }

        // phpredis 5.3 以下的 auth() 不支持数组参数，退回原始命令
        if (is_array($credentials) && version_compare(phpversion('redis'), '5.3.0', '<')) {
            $ok = $redis->rawCommand('auth', ...array_values($credentials));
        } else {
            $ok = $redis->auth($credentials);
        }
        if (!$ok) {
            throw new \RedisException('Redis auth failed');
        }
    }

    private function _ping()
    {
        try {
            return in_array($this->instance->ping(), [true, '+PONG', 'PONG'], true);
        } catch (\RedisException $e) {
            return false;
        }
    }

    public function __call($action, $arguments)
    {
        //$time = microtime(true);
        // SET NX 竞争失败、GET 未命中都会返回 false，只在闲置后主动探活。
        // 事务和管道中 ping 会被排队，无法探活，重连还会丢失已排队的命令。
        if ($this->instance === null
            || (time() - $this->lastCommandTime >= $this->idlePingInterval
                && $this->instance->getMode() === \Redis::ATOMIC && !$this->_ping())) {
            $this->instance = null;
            $this->_connect();
        }

        try {
            $result = call_user_func_array([$this->instance, $action], $arguments);
        } catch (\RedisException $e) {
            // 命令可能已经执行，不重放；丢弃异常连接，下次重新认证并选库。
            $this->instance = null;
            throw $e;
        }
        $this->lastCommandTime = time();

        //echo $action.'|'. (microtime(true) - $time) *1000 .'|'.json_encode($arguments)."<br><br>";

        //搜集redis调用次数
        Context::set('api_stats_redis_count', Context::get('api_stats_redis_count') + 1);

        return $result;
    }

    public function disconnect()
    {
        $redis = $this->instance;
        $this->instance = null;
        return $redis !== null && $redis->close();
    }

    function __destruct()
    {
        $this->disconnect();
    }
}
