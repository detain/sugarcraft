<?php

/**
 * Turkish translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'php://stderr açılamadı',
    'logger.cannot_open_target'      => 'günlük hedefi açılamadı: {target}',
    'logger.invalid_target'          => 'Günlükçü hedefi bir yol, kaynak veya null olmalıdır',
    'bubbletea.bad_factory'          => 'BubbleTea fabrikası run() metodu olan bir nesne döndürmelidir; alınan: {got}',
    'middleware.cannot_open_stream'   => '{target} açılamıyor',
    'middleware.stream_not_resource'  => '{target} bir kaynak olmalıdır',
    'bubbletea.requires_host_sshd'    => 'BubbleTea ara yazılımı yalnızca HostSshdTransport altında çalışır — InProcessTransport, denetleyici stdio ile bir sugar-pty ana sunucusu arasında bayt pompalar, bu nedenle bir Program\'ı satır içi bağlamak pompayla çarpışır. Ya Program\'ı denetleyici stdio\'suna bağlamak için Server::withTransport(new HostSshdTransport()) geçin ya da bir sarmalayıcı betikle Spawn ara yazılımına geçin (BubbleTea sınıf belgesine bakın).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() geçerli bir stdin kaynağı gerektirir',
    'transport.bad_stdout'            => 'InProcessTransport runChild() geçerli bir stdout kaynağı gerektirir',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() engelleyen bir stdout kaynağı gerektirir; engellemeyen akış pump çıktısını sessizce keser',
    'spawn.no_transport'              => 'Spawn ara yazılımı bir InProcessTransport gerektirir — Server::withTransport(new InProcessTransport()) ayarlayın veya HostSshd altında BubbleTea kullanın',
    'spawn.bad_factory_return'        => 'Spawn fabrikası cmd + isteğe bağlı env anahtarlarıyla bir dizi döndürmelidir; alınan {got}',
    'spawn.bad_cmd'                   => 'Spawn fabrikasının cmd\'si boş olmayan bir argv dizeleri listesi olmalıdır',
    'spawn.bad_env'                   => 'Spawn fabrikasının env değeri dize değerlerinden bir dizi olmalıdır',
    'transport.async_timeout'         => 'Zaman uyumsuz işlem {timeout} saniye sonra zaman aşımına uğradı',
    'keepalive.invalid_interval'      => 'Keepalive aralığı en az 1 saniye olmalıdır',
    'ratelimit.exceeded'              => 'İstek sınırı aşıldı. Daha sonra tekrar deneyin.',
    'ratelimit.unavailable_denying'   => 'Hız sınırlayıcı kullanılamıyor, bağlantı reddediliyor: {why}',
    'ratelimit.degraded_allowing'     => 'Hız sınırlayıcı bozulmuş durumda, bağlantıya izin veriliyor (fail-open): {why}',
    'ratelimit.state_lost'            => 'Hız sınırlayıcı durumu kaydedilemedi (bu güncelleme kaybedildi): {why}',
    'auth.unauthorized'               => 'Yetkisiz. ({reason})',
    'passwordauth.permission_denied'  => 'İzin reddedildi.',
    'certificateauth.required'        => 'Sertifika gerekiyor ancak sunulmadı.',
    'certificateauth.rejected'        => 'Sertifika reddedildi.',
    'certificateauth.env_missing'     => 'Ortamda istemci sertifikası yok (aranan: {vars}); sertifika ile kimlik doğrulama hiçbir şey denetlemedi.',
    'keyboardinteractive.auth_failed' => 'Kimlik doğrulama başarısız.',
    'keyboardinteractive.input_visible' => 'Bu uçbirim sessize alınmadı: buraya yazdığınız her şey geri yansıtılır.',
    'channel.exec_refused'            => 'Exec isteği reddedildi: {program}',
    'channel.env_dropped' => 'Eşten gelen ortam değişkenleri kabul edilen bütçeyi aştı ve atıldı.',
    'transport.pty_outside_loop' => 'pty() etkin pompalama döngüsü dışında çağrıldı',
    'transport.channel_outside_loop' => 'etkin pompalama döngüsü dışında keepalive kanalı yazımı',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive(), KeepaliveArming dikişi olmayan bir taşıcıda (HostSshdTransport bunlardan biridir) vurucu kuramaz; bunun yerine sshd\'nin ClientAliveInterval/ServerAliveInterval ayarını yapılandırın',
    'keyboardinteractive.bad_challenge' => 'Challenge {index} bir istem dizisi veya "prompt" anahtarınlı bir dizi olmalı; alınan: {got}.',
    'auth.reject_user' => 'kullanıcıya izin yok: {name}',
    'auth.reject_key' => 'anahtara izin yok: {fingerprint}',
    'auth.reject_unpaired' => 'anahtar istenen kullanıcıyla eşleşmiyor: {fingerprint} / {name}',
    'auth.reject_validation' => 'anahtar doğrulaması başarısız: {fingerprint}',
    'auth.allowlist_unsupported' => 'İzin listesi desteklenmeyen bir türe sahip bir giriş içeriyor: {type} — atlandı, asla eşleşemez',
    'authmethods.bad_list' => 'Context içindeki AuthMethods listesi bir dize değerleri listesi olmalıdır',
    'middleware.async_auth_failed' => 'kimlik doğrulama başarısız: {why}',
];
