<?php
namespace Woocan\Lock;

use Woocan\Core\Context;
use Woocan\Core\Pool;
use Woocan\Core\Interfaces\Lock as ILock;

class Redis implements ILock
{
    private $expire;
    private $config;
    const KEY_PREFIX = '_lock:';
    const Context_Key = 'context_locks';

    public function __construct($config)
    {
        if (!isset($config['pool_key'])) {
            throw new \Woocan\Core\MyException('FRAME_CONFIG_LESS', 'pool_key');
        }
        $this->config = $config;
        $this->expire = $config['cache_expire'] ?? 120;
    }

    private function _redis()
    {
        return Pool::factory($this->config['pool_key'])->pop();
    }

    public function Lock($club_id, $key, $expire = 0)
    {
        $ttl = max(1, (int)ceil($expire > 0 ? $expire : $this->expire));
        $mkey = $this->_getKey($club_id, $key);
        $token = 't:' . bin2hex(random_bytes(16));
        $redis = $this->_redis();

        for ($i = 0; $i < 3; $i++) {
            if ($i > 0) {
                Context::sleep(0.2);
            }
            if ($redis->set($mkey, $token, ['NX', 'EX' => $ttl])) {
                $this->_rememberLock($mkey, $token);
                return true;
            }
        }
        return false;
    }

    private function _rememberLock($mkey, $token)
    {
        $locks = Context::get(self::Context_Key);
        // 每个协程只注册一次兜底清理，手动释放后保留空数组作为已注册标志。
        if (IS_ENABLE_CO && $locks === null) {
            defer(function () {
                $this->_rememberUnlock();
            });
        }
        $locks[$mkey] = $token;
        Context::set(self::Context_Key, $locks);
    }

    public function unLock($club_id, $key)
    {
        return $this->_release($this->_getKey($club_id, $key));
    }

    private function _release($mkey)
    {
        $locks = Context::get(self::Context_Key);
        if (!isset($locks[$mkey])) {
            return false;
        }

        $redis = $this->_redis();
        // 校验与删除非原子，锁在两条命令之间易主时仍可能误删。
        $result = $redis->get($mkey) === $locks[$mkey] ? $redis->del($mkey) : 0;
        if ($result === 0 || $result === 1) {
            unset($locks[$mkey]);
            Context::set(self::Context_Key, $locks);
        }
        return $result === 1;
    }

    private function _rememberUnlock()
    {
        foreach (Context::get(self::Context_Key) ?? [] as $mkey => $token) {
            try {
                $this->_release($mkey);
            } catch (\Throwable $e) {
                // 清理失败的锁由 Redis 到期释放，继续处理其余锁。
                \Woocan\Core\Log::error("Redis unlock failed: $mkey, " . $e->getMessage());
            }
        }
    }

    private function _getKey($club_id, $key)
    {
        return self::KEY_PREFIX . $club_id . '-' . $key;
    }

    public function __destruct()
    {
        $this->_rememberUnlock();
    }
}
