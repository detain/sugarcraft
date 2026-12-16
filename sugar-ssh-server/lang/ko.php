<?php

/**
 * Korean translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'php://stderr을(를) 열 수 없음',
    'logger.cannot_open_target'      => '로그 대상을 열 수 없음: {target}',
    'logger.invalid_target'          => '로거 대상은 경로, 리소스 또는 null이어야 합니다',
    'bubbletea.bad_factory'          => 'BubbleTea 팩터리는 run() 메서드가 있는 객체를 반환해야 합니다; 받음: {got}',
    'middleware.cannot_open_stream'   => '{target}을(를) 열 수 없습니다',
    'middleware.stream_not_resource'  => '{target}은(는) 리소스여야 합니다',
    'bubbletea.requires_host_sshd'    => 'BubbleTea 미들웨어는 HostSshdTransport 환경에서만 작동합니다 — InProcessTransport는 관리자 stdio와 sugar-pty 마스터 간에 바이트를 전송하므로, Program을 인라인으로 마운트하면 전송과 충돌합니다. Server::withTransport(new HostSshdTransport())를 전달해 관리자의 stdio에 Program을 마운트하거나, 래퍼 스크립트를 쓰는 Spawn 미들웨어로 이전하세요(BubbleTea 클래스 문서 참조).',
    'transport.bad_stdin'             => 'InProcessTransport runChild()에는 유효한 stdin 리소스가 필요합니다',
    'transport.bad_stdout'            => 'InProcessTransport runChild()에는 유효한 stdout 리소스가 필요합니다',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild()에는 차단된 stdout 리소스가 필요합니다. 차단되지 않은 스트림은 pump 출력을 조용히 잘라냅니다',
    'spawn.no_transport'              => 'Spawn 미들웨어에는 InProcessTransport가 필요합니다 — Server::withTransport(new InProcessTransport())를 설정하거나 HostSshd 환경에서 BubbleTea를 사용하세요',
    'spawn.bad_factory_return'        => 'Spawn 팩토리는 cmd 키와 선택적 env 키가 있는 배열을 반환해야 합니다; 가져온 값 {got}',
    'spawn.bad_cmd'                   => 'Spawn 팩토리의 cmd는 비어 있지 않은 argv 문자열 목록이어야 합니다',
    'spawn.bad_env'                   => 'Spawn 팩토리의 env는 문자열 값 배열이어야 합니다',
    'transport.async_timeout'         => '비동기 작업이 {timeout}초 후 시간 초과되었습니다',
    'keepalive.invalid_interval'      => 'keepalive 간격은 최소 1초 이상이어야 합니다',
    'ratelimit.exceeded'              => '요청 제한을 초과했습니다. 나중에 다시 시도하세요.',
    'ratelimit.unavailable_denying'   => '속도 제한기를 사용할 수 없어 연결을 거부합니다: {why}',
    'ratelimit.degraded_allowing'     => '속도 제한기가 저하되었습니다. 연결을 허용합니다 (fail-open): {why}',
    'ratelimit.state_lost'            => '속도 제한기 상태를 저장할 수 없습니다 (이 업데이트는 손실됩니다): {why}',
    'auth.unauthorized'               => '권한이 없습니다. ({reason})',
    'passwordauth.permission_denied'  => '권한이 거부되었습니다.',
    'certificateauth.required'        => '증명서가 필요하지만 제시되지 않았습니다.',
    'certificateauth.rejected'        => '증명서가 거부되었습니다.',
    'certificateauth.env_missing'     => '환경에 클라이언트 인증서가 없습니다(검색함: {vars}); 인증서 인증이 무조건 검증하지 못했습니다.',
    'keyboardinteractive.auth_failed' => '인증에 실패했습니다.',
    'keyboardinteractive.input_visible' => '이 터미널은 음소거되지 않았습니다: 여기에 입력한 모든 내용이 표시됩니다.',
    'channel.exec_refused'            => 'Exec 요청이 거부됨: {program}',
    'channel.env_dropped' => '피어의 환경 변수가 허용 한도를 초과하여 제거되었습니다.',
    'transport.pty_outside_loop' => 'pty()가 활성 풀프 루프 외에서 호출되었습니다',
    'transport.channel_outside_loop' => '활성 풀프 루프 외에서 킵얼라이브 채널 쓰기',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive()는 KeepaliveArming 이음새가 없는 트랜스포트(HostSshdTransport가 해당)에는 비트를 설치할 수 없습니다. 대신 sshd의 ClientAliveInterval/ServerAliveInterval을 구성하세요',
    'keyboardinteractive.bad_challenge' => '챌맹지 {index}는 프롬프트 문자열 또는 문자열 "prompt" 키가 있는 배열이어야 합니다; 받은 값: {got}.',
    'auth.reject_user' => '사용자가 허용되지 않았습니다: {name}',
    'auth.reject_key' => '키가 허용되지 않았습니다: {fingerprint}',
    'auth.reject_unpaired' => '키가 요청된 사용자와 항상이 아닙니다: {fingerprint} / {name}',
    'auth.reject_validation' => '키 검증 실패: {fingerprint}',
    'auth.allowlist_unsupported' => '인증 허용 목록에 지원되지 않는 형식({type})의 항목이 있습니다 — 건너뛰며 절대 일치하지 않습니다',
    'authmethods.bad_list' => 'Context의 AuthMethods 목록은 문자열 값 목록이어야 합니다',
    'middleware.async_auth_failed' => '인증 실패: {why}',
];
