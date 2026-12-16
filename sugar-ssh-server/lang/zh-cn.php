<?php

/**
 * Simplified Chinese translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => '无法打开 php://stderr',
    'logger.cannot_open_target'      => '无法打开日志目标：{target}',
    'logger.invalid_target'          => '日志记录器目标必须是路径、资源或 null',
    'bubbletea.bad_factory'          => 'BubbleTea 工厂必须返回具有 run() 方法的对象；实际：{got}',
    'middleware.cannot_open_stream'   => '无法打开 {target}',
    'middleware.stream_not_resource'  => '{target} 必须是资源',
    'bubbletea.requires_host_sshd'    => 'BubbleTea 中间件只能在 HostSshdTransport 下工作 — InProcessTransport 在 supervisor 的 stdio 与 sugar-pty 主端之间泵送字节，因此内联挂载 Program 会与泵送冲突。请传入 Server::withTransport(new HostSshdTransport()) 将 Program 挂载到 supervisor 的 stdio，或改用带包装脚本的 Spawn 中间件（参见 BubbleTea 类文档）。',
    'transport.bad_stdin'             => 'InProcessTransport runChild() 需要有效的 stdin 资源',
    'transport.bad_stdout'            => 'InProcessTransport runChild() 需要有效的 stdout 资源',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() 需要阻塞的 stdout 资源；非阻塞流会静默截断 pump 输出',
    'spawn.no_transport'              => 'Spawn 中间件需要 InProcessTransport — 请设置 Server::withTransport(new InProcessTransport())，或在 HostSshd 下使用 BubbleTea',
    'spawn.bad_factory_return'        => 'Spawn 工厂必须返回带有 cmd + 可选 env 键的数组；得到 {got}',
    'spawn.bad_cmd'                   => 'Spawn 工厂 cmd 必须是非空的 argv 字符串列表',
    'spawn.bad_env'                   => 'Spawn 工厂 env 必须是字符串值的数组',
    'transport.async_timeout'         => '异步操作在 {timeout} 秒后超时',
    'keepalive.invalid_interval'      => 'keepalive 间隔必须至少为 1 秒',
    'ratelimit.exceeded'              => '请求频率超限，请稍后重试。',
    'ratelimit.unavailable_denying'   => '速率限制器不可用，正在拒绝连接：{why}',
    'ratelimit.degraded_allowing'     => '速率限制器已降级，允许连接（失败放开）：{why}',
    'ratelimit.state_lost'            => '无法保存速率限制器状态（此更新将丢失）：{why}',
    'auth.unauthorized'               => '未授权。（{reason}）',
    'passwordauth.permission_denied'  => '权限被拒绝。',
    'certificateauth.required'        => '需要证书但未提供。',
    'certificateauth.rejected'        => '证书被拒绝。',
    'certificateauth.env_missing'     => '环境中没有客户端证书（已查找: {vars}）；证书认证未检查任何内容。',
    'keyboardinteractive.auth_failed' => '认证失败。',
    'keyboardinteractive.input_visible' => '此终端未静音: 您在此处输入的任何内容都会被回显.',
    'channel.exec_refused'            => 'Exec 请求被拒绝：{program}',
    'channel.env_dropped' => '对端提供的环境变量超出允许的预算，已被丢弃。',
    'transport.pty_outside_loop' => 'pty() 在活动的泵循环之外被调用',
    'transport.channel_outside_loop' => '在活动的泵循环之外写入保活通道',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() 无法在不具备 KeepaliveArming 接口的 transport（HostSshdTransport 即是）上装载心跳；请改为配置 sshd 的 ClientAliveInterval/ServerAliveInterval',
    'keyboardinteractive.bad_challenge' => 'Challenge {index} 必须是提示字符串或带字符串 "prompt" 键的数组；得到：{got}。',
    'auth.reject_user' => '不允许的用户：{name}',
    'auth.reject_key' => '不允许的密钥：{fingerprint}',
    'auth.reject_unpaired' => '密钥与请求的用户不匹配：{fingerprint} 作为 {name}',
    'auth.reject_validation' => '密钥验证失败：{fingerprint}',
    'auth.allowlist_unsupported' => '认证允许列表包含不受支持的类型条目：{type} — 已跳过，永远不会匹配',
    'authmethods.bad_list' => 'Context 中的 AuthMethods 列表必须是字符串值的列表',
    'middleware.async_auth_failed' => '认证失败：{why}',
];
