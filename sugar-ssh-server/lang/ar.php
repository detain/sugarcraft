<?php

/**
 * Arabic translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'تعذر فتح php://stderr',
    'logger.cannot_open_target'      => 'تعذر فتح هدف السجل: {target}',
    'logger.invalid_target'          => 'هدف المسجل يجب أن يكون مسارًا أو موردًا أو null',
    'bubbletea.bad_factory'          => 'مصنع BubbleTea يجب أن يُرجع كائنًا له طريقة run(); تم الحصول على: {got}',
    'middleware.cannot_open_stream'   => 'تعذر فتح {target}',
    'middleware.stream_not_resource'  => 'يجب أن يكون {target} موردًا',
    'bubbletea.requires_host_sshd'    => 'لا يعمل وسيط BubbleTea إلا تحت HostSshdTransport — ينقل InProcessTransport البايتات بين stdio المشرف وmaster خاص بـ sugar-pty، لذا يتعارض تركيب Program مباشرة مع هذا النقل. مرر إما Server::withTransport(new HostSshdTransport()) لتركيب Program على stdio المشرف، أو انتقل إلى وسيط Spawn مع نص غلاف (انظر وثائق فئة BubbleTea).',
    'transport.bad_stdin'             => 'يتطلب runChild() في InProcessTransport موردًا صالحًا لـ stdin',
    'transport.bad_stdout'            => 'يتطلب runChild() في InProcessTransport موردًا صالحًا لـ stdout',
    'transport.nonblocking_stdout' => 'يتطلب runChild() في InProcessTransport موردًا لـ stdout حاجزًا؛ فالتدفق غير الحاجز يقتطع مخرجات pump بصمت',
    'spawn.no_transport'              => 'يتطلب وسيط Spawn وجود InProcessTransport — عيّن Server::withTransport(new InProcessTransport()) أو استخدم BubbleTea تحت HostSshd',
    'spawn.bad_factory_return'        => 'يجب أن تُعيد مصانِع Spawn مصفوفة بالمفتاحين cmd و env الاختياري؛ المُحصل {got}',
    'spawn.bad_cmd'                   => 'يجب أن يكون cmd في مصانع Spawn قائمة غير فارغة من سلاسل argv',
    'spawn.bad_env'                   => 'يجب أن يكون env في مصنع Spawn مصفوفة من القيم النصية',
    'transport.async_timeout'         => 'انتهت مهلة العملية غير المتزامنة بعد {timeout} ثانية',
    'keepalive.invalid_interval'      => 'يجب أن تكون فترة keepalive ثانية واحدة على الأقل',
    'ratelimit.exceeded'              => 'تم تجاوز حد الطلبات. حاول مرة أخرى لاحقًا.',
    'ratelimit.unavailable_denying'   => 'محدّ معدل الطلبات غير متاح، يتم رفض الاتصال: {why}',
    'ratelimit.degraded_allowing'     => 'محدّ معدل الطلبات في حالة تدهور، يتم السماح بالاتصال (فتح عند الخطأ): {why}',
    'ratelimit.state_lost'            => 'تعذّر حفظ حالة محدّ الطلبات (هذا التحديث مفقود): {why}',
    'auth.unauthorized'               => 'غير مصرح. ({reason})',
    'passwordauth.permission_denied'  => 'تم رفض الإذن.',
    'certificateauth.required'        => 'مطلوب شهادة ولكن لم يتم تقديم أي شهادة.',
    'certificateauth.rejected'        => 'تم رفض الشهادة.',
    'certificateauth.env_missing'     => 'لا توجد شهادة عميل في البيئة (تمت البحث عن: {vars})؛ لم يتحقق التوثيق بالشهادة من شيء.',
    'keyboardinteractive.auth_failed' => 'فشلت المصادقة.',
    'keyboardinteractive.input_visible' => 'لم يتم إسكات هذا الطرفية: كل ما تكتبه هنا يظهر على الشاشة.',
    'channel.exec_refused'            => 'تم رفض طلب Exec: {program}',
    'channel.env_dropped' => 'تم إسقاط متغيرات البيئة الواردة من الند لأنها تجاوزت الميزانية المقبولة.',
    'transport.pty_outside_loop' => 'تم استدعاء pty() خارج حلقة الضخ النشطة',
    'transport.channel_outside_loop' => 'كتابة قناة الاحتفاظ بالنبض خارج حلقة الضخ النشطة',
    'server.keepalive_unsupported_transport' => 'لا يمكن لـ Server::withKeepalive() تجهيز نبضة على ناقل يفتقر إلى درز KeepaliveArming (HostSshdTransport أحدها)؛ قم بتكوين ClientAliveInterval/ServerAliveInterval في sshd بدلاً من ذلك',
    'keyboardinteractive.bad_challenge' => 'يجب أن يكون التحدي {index} سلسلة مطالبة نصية أو مصفوفًا يحتوي على مفتاح "prompt" نصي؛ تم الحصول على: {got}.',
    'auth.reject_user' => 'المستخدم غير مسموح به: {name}',
    'auth.reject_key' => 'المفتاح غير مسموح به: {fingerprint}',
    'auth.reject_unpaired' => 'المفتاح غير مرتبط بالمستخدم المطلوب: {fingerprint} باسم {name}',
    'auth.reject_validation' => 'فشل التحقق من المفتاح: {fingerprint}',
    'auth.allowlist_unsupported' => 'قائمة السماح للمصادقة تحتوي على مدخل من نوع غير مدعوم: {type} — تم تجاهله، لا يمكن أن يطابق أبدًا',
    'authmethods.bad_list' => 'يجب أن تكون قائمة AuthMethods في Context قائمة بالقيم النصية',
    'middleware.async_auth_failed' => 'فشلت المصادقة: {why}',
];
