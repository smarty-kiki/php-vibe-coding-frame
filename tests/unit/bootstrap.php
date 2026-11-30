<?php

// PHPUnit 引导：走与 CLI 入口相同的初始化路径，但不加载 command/ 的命令分发。
// CLI 环境里没有 nginx 的 fastcgi_param ENV，默认 development——与本地开发一致。
// 单元测试的覆盖率事件由 coverage_prepend.php 按 HARNESS_COVERAGE_SOURCE=unit 单独标记，
// 与页面 / 接口 / CLI / 队列的黑盒覆盖率分开统计，互不混入。

error_reporting(E_ALL);
ini_set('display_errors', 'on');

$_SERVER['ENV'] = getenv('ENV') ?: 'development';

chdir(dirname(__DIR__, 2));

include dirname(__DIR__, 2).'/bootstrap.php';

// 测试基类不在 PSR-4 自动加载范围内（项目本身使用 class map），显式引入
require __DIR__.'/DemoTestCase.php';
