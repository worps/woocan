<?php
/**
 * Created by PhpStorm.
 * User: ASUS
 * Date: 2019/12/13
 * Time: 23:01
 */

namespace Woocan\Midware;

/**
 * Class Idempotent
 * @package \Woocan\Lib
 * 幂等性控制
 */
use \Woocan\Core\Context;
use \Woocan\Core\Interfaces\Midware as IMidware;

class Idempotent implements IMidware
{
    const Table_Length = 20480;
    const Data_Field_Length = 10240;
    const Expire_Check_Time = 60;

    private $table;
    private $lastCheckTime;

    public function initial($config)
    {
        $this->table = \Woocan\Core\Table::create('ConnUidFdTable', self::Table_Length, [
            ['data', \Swoole\Table::TYPE_STRING, self::Data_Field_Length],
            ['create_time', \Swoole\Table::TYPE_INT, 4]
        ]);
        $this->lastCheckTime = new \Swoole\Atomic(time());
    }

    /* 清理过期数据 */
    private function _clear()
    {
        $time = time();

        $last = $this->lastCheckTime->get();
        if ($last + self::Expire_Check_Time <= $time && $this->lastCheckTime->cmpset($last, $time)) {
            $keys = [];
            foreach ($this->table as $k => $row) {
                if ($row['create_time'] + self::Expire_Check_Time <= $time) {
                    $keys[$k] = $row['create_time'];
                }
            }
            foreach ($keys as $k => $createdAt) {
                if ($this->table->get($k, 'create_time') === $createdAt) {
                    $this->table->del($k);
                }
            }
        }
    }

    function start($params)
    {
        $this->_clear();
        if (isset($params['_id'])) {
            $row = $this->table->get($params['_id']);
            $result = $row && $row['create_time'] + self::Expire_Check_Time > time()
                ? json_decode($row['data'], true) : null;
            // 命中后路由仍会调用 end()，避免重复请求延长有效期。
            Context::baseCoSet('_idempotent_hit', (bool)$result);
            return $result;
        }
        return null;
    }

    function end($response)
    {
        if (strlen($response) < self::Data_Field_Length) {
            $params = \Woocan\Core\Request::getParams();

            if (isset($params['_id']) && is_string($response) && !Context::baseCoGet('_idempotent_hit')) {
                $this->table->set($params['_id'], [
                    'data' => $response,
                    'create_time' => time(),
                ]);
            }
        }
    }
}