<?php

/**
 * Korean translations for candy-sql.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.no_file' => 'SQLite 파일을 찾을 수 없음: {path}',
    'complete.in_literal' => '문자열이나 주석 안에서는 완성할 수 없습니다',
    'complete.nothing' => '완성할 항목이 없습니다 — 키워드의 앞부분을 입력하세요',
    'complete.none_keyword' => '"{word}"을(를) 완성하는 키워드가 없습니다',
    'complete.none_table' => '"{word}"을(를) 완성하는 테이블이 없습니다',
    'complete.none_column' => '"{word}"을(를) 완성하는 열이 없습니다',
    'complete.none_qualified' => '{qualifier}에 "{word}"을(를) 완성하는 열이 없습니다',
    'complete.list' => '"{word}" 완성 후보 {count}개: {list}{more}',
    'complete.done' => '완성됨 {word} → {insert}',
    'complete.inserted' => '삽입됨 {insert}',
    'edit.refuse_readonly' => '읽기 전용 세션입니다 — 편집이 비활성화되었습니다',
    'edit.refuse_no_table' => '먼저 테이블 미리보기를 여세요 — 쿼리 결과는 제자리에서 편집할 수 없습니다',
    'edit.refuse_no_rows' => '커서 아래에 행이 없습니다',
    'edit.refuse_no_pk' => '이 테이블에는 기본 키가 없습니다 — 행을 안전하게 지정할 수 없으니 쿼리 창에서 문을 작성하세요',
    'edit.refuse_pk_hidden' => '이 행의 기본 키가 NULL이거나 바이너리 자리표시자입니다 — 지정할 수 없습니다',
    'edit.refuse_binary' => '바이너리 또는 큰 셀은 여기서 편집할 수 없습니다 — 쿼리 창에서 문을 사용하세요',
    'edit.refuse_schema' => '{table}의 스키마를 읽을 수 없습니다 — 편집이 거부되었습니다',
    'edit.prompt_cell' => '{table}.{column} 편집 = {value}  (Enter 미리보기 · Ctrl+N NULL · Esc 취소)',
    'edit.prompt_insert' => '{table}에 새 행 — {column} ({type}) [{n}/{total}] = {value}  (Enter 다음 · 비움 = DEFAULT · Ctrl+N NULL · Esc 취소)',
    'edit.prompt_confirm' => '{sql}  (Enter 확정 · Esc 취소)',
    'edit.cancelled' => '편집이 취소되었습니다',
    'edit.unchanged' => '값이 변경되지 않았습니다 — 아무것도 쓰지 않았습니다',
    'edit.done_update' => '{table}에서 1개 행을 갱신했습니다',
    'edit.done_insert' => '{table}에 1개 행을 삽입했습니다',
    'edit.done_delete' => '{table}에서 1개 행을 삭제했습니다',
    'edit.none_changed' => '변경된 행이 없습니다 — 값이 이미 같거나 행이 없습니다. 미리보기를 새로 고쳤습니다',
    'edit.failed' => '쓰기 실패 — 롤백됨, 변경 없음: {reason}',
    'edit.too_many' => '거부됨: 이 문은 {count}개 행에 영향을 줍니다 — 롤백됨, 변경 없음',
    'ui.title.tables' => ' 테이블 ',
    'ui.title.rows' => ' 행 ',
    'ui.title.query' => ' 쿼리 ',
    'ui.title.admin' => ' 관리 ',
    'ui.title.explain' => ' 실행 계획 ',
    'ui.help.query' => 'tab  창 전환  ·  ctrl+r / ctrl+e / ctrl+enter  실행  ·  enter  줄바꿈  ·  ↑/↓  기록  ·  esc / ctrl+c  실행 중 취소  ·  ctrl+c  유휴 시 종료',
    'ui.help.rows' => 'tab  창 전환  ·  j/k  행  ·  h/l  셀  ·  e  편집  ·  o  새 행  ·  D  삭제  ·  y  복사  ·  x  내보내기  ·  q / esc  종료',
    'ui.help.browse' => 'tab  창 전환  ·  enter  테이블 불러오기  ·  x  내보내기  ·  i  가져오기  ·  q / esc  종료',
    'ui.help.empty' => 'tab  창 전환  ·  q / esc  종료',
    'param.prompt' => '플레이스홀더 {index}/{total} ({label}) - 값 입력 후 Enter 바인딩(비우면 NULL), Esc 취소',
    'param.line' => '파라미터 {label} ({index}/{total}) = {value} · 비움 = NULL · Enter 다음 · Esc 취소',
    'param.cancel' => '파라미터 입력 취소 - 쿼리 미실행',
    'param.mixed' => '?와 :name 혼용은 지원되지 않습니다 - 한 가지 형식만 사용',
    'help.title' => '키 도움말 - {pane} 패널',
    'help.close' => '아무 키나 눌러 닫기',
    'help.cycle' => '포커스 패널 전환',
    'help.list_cursor' => '리스트 커서 이동',
    'help.editor_cursor' => '에디터 커서 이동',
    'help.cell_cursor' => '셀 커서 이동',
    'help.page_browse' => '테이블 미리보기를 100행 단위 창으로 페이지 이동',
    'help.edit_cell' => '커서 아래 셀 편집',
    'help.insert_row' => '행 삽입',
    'help.delete_row' => '커서 아래 행 삭제',
    'help.yank_cell' => '셀을 클립보드로 복사',
    'help.load_table' => '강조된 테이블 불러오기',
    'help.newline' => '에디터에서 줄바꿈',
    'help.run' => '쿼리 실행',
    'help.fav_add' => '즐겨찾기에 저장',
    'help.fav_remove' => '즐겨찾기에서 제거',
    'help.backspace' => '마지막 문자 삭제',
    'help.file_line' => '내보내기 / 가져오기 줄 열기',
    'help.history_trend' => '히스토리 추세 읽기',
    'help.tx' => '트랜잭션 제어 (:tx)',
    'help.param_prompt' => '바인딩된 매개변수마다 입력',
    'help.overlay' => '이 키 도움말',
    'help.quit' => '패널별 실행 취소 / 종료',
    'help.cancel_quit' => '실행 중 쿼리 취소, 없으면 종료',
    'help.ad_pause' => '자동 새로고침 일시정지/재개',
    'help.ad_reset' => '페이지 데이터 갱신 (캐시 폐기)',
    'help.ad_rows' => '행 이동',
    'help.ad_edit' => '선택 변수 편집',
    'help.ad_rw_filter' => '읽기/쓰기 필터 전환',
    'help.ad_search' => '검색 입력으로 포커스',
    'help.ad_sleeping_filter' => 'sleeping 숨김 전환',
    'help.ad_background_filter' => '백그라운드 숨김 전환',
    'help.ad_info_filter' => '전체 정보 푸터 전환',
    'help.ad_kill' => '연결/쿼리 kill 대기',
    'help.ad_detail_tabs' => '세부 탭에 포커스; Tab / 1 - 3 전환, Esc 나가기',
    'help.ad_confirm' => '대기된 동작 실행 (아니면 취소)',
    'help.ad_stage' => '커밋 준비 (PerfSchema)',
    'help.ad_units' => '단위 표시 전환 (Reports)',
    'help.ad_csv' => '페이지 상태에 CSV 생성 (Reports)',
    'help.ad_alerts' => '모든 알림 해제 (Dashboard)',
    'help.ad_debug' => '로그 / 오류 레인 지움 (Debug)',
    'help.ad_pages' => '관리 페이지 전환',
    'yank.refuse_no_cell' => '커서 아래 셀이 없습니다',
    'yank.osc52' => '클립보드로 셀 복사 — 터미널이 OSC 52를 무시할 수 있음',
    'yank.plain' => '이 터미널은 OSC 52 미지원 — 셀 텍스트: {text}',
    'yank.plain_null' => '이 터미널은 OSC 52 미지원 — 셀이 NULL임',
    'yank.too_big' => '셀이 {bytes}바이트 — OSC 52 한도 초과',
    'ui.help.result' => 'tab  창 전환  ·  j/k  행  ·  h/l  셀  ·  y  복사  ·  x  내보내기  ·  q / esc  종료',
    'ui.help.admin' => '1-{count}  페이지 선택  ·  j/k  이동  ·  p  일시정지  ·  r  초기화  ·  tab  창 전환  ·  q  뒤로  ·  esc  대화상자 또는 실행 중 쿼리 취소',
    'ui.no_tables' => '(테이블 없음)',
    'ui.no_match' => '(일치 없음)',
    'ui.loading' => '불러오는 중…',
    'ui.empty' => '(비어 있음)',
    'ui.admin_unavailable' => '관리 페이지를 사용할 수 없습니다: {reason}',
    'ui.error' => '오류: {message}',
    'io.prompt_export' => 'CSV로 → {path}  (Enter 쓰기 · Esc 취소)',
    'io.prompt_replace' => '{path}을(를) 바꾸시겠습니까?  (Enter 확인 · Esc 취소)',
    'io.prompt_import_path' => 'CSV 가져오기 ← {path}  (Enter · Esc 취소)',
    'io.prompt_import_table' => '{source} 가져오기 → 테이블 {table}  (Enter · Esc 취소)',
    'bar.tables' => '테이블: {count}',
    'bar.cycle' => 'Tab:전환',
    'bar.navigate' => '↑↓:이동',
    'bar.load' => 'Enter:불러오기',
    'bar.run' => 'Ctrl+R:실행',
    'bar.select' => '1-{count}:선택',
    'bar.nav' => 'j/k:이동',
    'bar.quit' => 'q:종료',
    'bar.paused' => '[일시정지됨]',
    'bar.tx' => '[TX]',
    'picker.title' => '저장된 연결',
    'picker.help' => '[↑↓/j/k] 선택   [Enter] 연결   [q] 취소',
    'result.empty' => '(결과 집합이 비어 있습니다)',
    'explain.no_plan' => '(쿼리 계획 없음 — 쿼리가 행을 반환하지 않았습니다)',
    'explain.title' => ' 쿼리 계획 ',
    'status.live_refresh_off' => '관리 실시간 새로고침 비활성화 — TLS 검증 ssl-mode (동기 전송만 해당)',
    'status.async_failed' => '비동기 명령 실패: {message}',
    'status.file_cancelled' => '파일 입력 취소됨',
    'status.path_required' => '경로가 필요합니다 — Esc 취소',
    'status.no_such_file' => '파일이 없습니다 — 계속 입력하거나 Esc로 취소',
    'status.table_required' => '대상 테이블 이름을 입력하세요 — Esc 취소',
    'status.export_failed' => '내보내기 실패: {message}',
    'status.exported' => '{count}개 행을 {path}(으)로 내보냈습니다',
    'status.export_nothing' => '내보낼 항목이 없습니다 — 쿼리를 실행하거나 테이블을 먼저 선택하세요',
    'status.import_failed' => '가져오기 실패: {message}',
    'status.imported' => '{path}을(를) {table}(으)로 가져왔습니다',
    'status.history' => '기록 {pos}/{count}',
    'status.conn_lost' => '연결이 끊어졌습니다. 다시 시도하세요',
    'status.destructive' => '⚠ 파괴적 구문 — 확인하려면 수정 없이 ctrl+r을 다시 누르세요',
    'status.running' => '쿼리 실행 중…',
    'status.explain_failed' => 'EXPLAIN 실패: {message}',
    'status.explain_plan' => '실행 계획 — 쿼리 실행이나 테이블 미리보기가 이를 대체합니다',
    'status.end_of_table' => '테이블 끝 — 다음 페이지 없음',
    'status.first_page' => '이미 첫 페이지입니다',
    'status.nothing_to_save' => '저장할 내용이 없습니다',
    'status.saved' => '저장됨 ({count})',
    'status.removed' => '삭제됨 ({count})',
    'status.affected_one' => '1개 행 수정됨',
    'status.affected' => '{count}개 행 수정됨',
    'status.row_one' => '1개 행',
    'status.rows' => '{count}개 행',
    'status.page' => '{page}페이지 (행 {first}–{last})',
    'editor.placeholder' => '-- SQL을 입력하세요, ctrl+r로 실행 --',
    'err.async_query_unsupported' => '이 드라이버는 비동기 쿼리를 지원하지 않습니다',
    'err.async_browse_unsupported' => '이 드라이버는 비동기 탐색을 지원하지 않습니다',
    'dash.title' => '성능 대시보드',
    'dash.fetching' => '서버 지표를 가져오는 중...',
    'dash.back_hint' => '[q]를 누르면 테이블 보기로 돌아갑니다',
    'dash.recent_queries' => '최근 쿼리',
    'dash.no_queries' => '(아직 쿼리 없음)',
    'dash.header_pg' => '성능 대시보드{status} | PostgreSQL {version}{uptime}',
    'dash.header_mysql' => '성능 대시보드{status} | MySQL {version} | 가동 시간: {uptime}',
    'dash.uptime_segment' => ' | 가동 시간: {uptime}',
    'pane.process_list' => '프로세스 목록',
    'pane.variables' => '변수',
    'pane.status' => '상태',
    'pane.query_stats' => '쿼리 통계',
    'pane.dashboard' => '대시보드',
    'pane.table_stats' => '테이블 통계',
    'pane.perf_schema' => 'Performance Schema',
    'pane.debug' => '디버그',
    'page.no_data' => '아직 사용할 수 있는 데이터가 없습니다.',
    'page.error' => '오류: {message}',
    'page.loading' => '불러오는 중…',
    'page.fetching' => '서버에서 데이터를 가져오는 중입니다.',
    'debug.title' => '디버그 로그',
    'debug.entries' => ' ({count}개 항목)',
    'debug.errors_only' => '[오류만]',
    'debug.empty' => '(로그 항목 없음)',
    'debug.more' => '↑ {count}개 더 있음',
    'debug.help' => '[j/k] 이동  [f] 오류만  [c] 지우기  [q] 뒤로',
    'reports.cannot_access' => '성능 보고서에 접근할 수 없습니다: {message}',
    'reports.title' => '성능 보고서',
    'reports.categories' => '카테고리',
    'reports.no_data' => '(데이터 없음)',
    'reports.loading' => '보고서를 불러오는 중…',
    'reports.loading_one' => '{caption} 불러오는 중…',
    'reports.no_data_for' => '{caption}에 사용할 수 있는 데이터가 없습니다',
    'reports.help' => '[j/k] 행 이동  [h/l] 카테고리  [[]/[]] 보고서  [,/.] 열  [c] 단위  [r] 새로고침  [x] 내보내기  [q] 뒤로',
    'reports.unavailable' => '성능 보고서를 사용할 수 없음',
    'reports.ensure' => 'MySQL 5.6.6 이상에서 performance_schema=enabled이고 sys 스키마가 설치되어 있는지 확인하세요.',
    'conn.kill_cancelled' => 'Kill 취소됨',
    'conn.none_selected' => '선택된 연결 없음',
    'conn.refuse_background' => '백그라운드 스레드 종료를 거부했습니다',
    'conn.verb_kill_query' => '쿼리 Kill',
    'conn.verb_kill' => 'Kill',
    'conn.sent' => '{verb}을(를) 연결 {id}에 보냈습니다',
    'conn.failed' => '연결 {id}에 대한 {verb} 실패',
    'conn.confirm_verb_query' => '실행 중인 쿼리 취소:',
    'conn.confirm_verb_kill' => 'KILL',
    'conn.confirm' => '{verb} 연결 {id} ({user}@{host})?  [y] 확인   [다른 키] 취소',
    'conn.help_empty' => '[j/k] 이동  [f] 필터  [r] 새로고침',
    'conn.help_full' => '[j/k] 이동  [K] kill  [X] 쿼리 kill  [f] 필터  [r] 새로고침',
    'conn.help_tabs' => '[tab/1-3] 세부 탭  [esc] 완료',
    'conn.footer_rows' => '연결 {total}개',
    'conn.tab_details' => '세부 정보',
    'conn.tab_attributes' => '속성',
    'conn.tab_mdl' => 'MDL',
    'conn.detail_none' => '스레드 {id}의 {tab} 데이터가 없습니다',
    'conn.detail_pending' => '스레드 {id}: [enter]를 눌러 {tab} 불러오기',
    'conn.vars_fail' => '서버 변수를 가져올 수 없습니다',
    'vars.load_fail' => '변수를 불러올 수 없습니다: {message}',
    'vars.unknown_error' => '알 수 없는 오류',
    'vars.not_dynamic' => '오류 1238: \'{name}\'은(는) 동적이 아닙니다 — [p]를 눌러 PERSIST_ONLY 사용',
    'vars.new_value' => '새 값 > ',
    'vars.edit_head' => '편집 ({mode}) {name} (현재: {current})',
    'vars.scope_explain' => 'GLOBAL = 런타임만 (재시작 시 사라짐) · PERSIST = 런타임 + 설정 파일 · PERSIST_ONLY = 설정 파일만 (다음 재시작 시 적용)',
    'vars.edit_help' => '새 값을 입력하세요, [p] 모드 전환, [Enter] 확인, [Esc] 취소',
    'reports.back' => '[q] 뒤로',
    'err.dsn_empty' => 'DSN은 비워 둘 수 없습니다',
    'err.dsn_no_separator' => '잘못된 DSN: "://" 구분자가 없습니다',
    'err.driver_unsupported' => '지원되지 않는 드라이버: {driver}',
    'err.dsn_sqlite_invalid' => '잘못된 SQLite DSN',
    'err.dsn_parse_failed' => '잘못된 DSN: parse_url() 실패',
    'err.dsn_no_host' => '잘못된 DSN: 호스트가 없습니다',
    'err.driver_choose' => '지원되지 않는 드라이버: {driver} — {list} 중에서 선택하세요',
    'err.args_missing' => '필수 인수가 없습니다: --driver와 --db를 모두 지정하세요 (또는 --dsn 사용)',
    'err.opt_needs_value' => '--{name} 옵션에는 값이 필요합니다',
    'err.opt_unknown' => '알 수 없는 옵션: --{name}',
    'err.csv_not_found' => 'CSV 파일을 찾을 수 없습니다: {path}',
    'err.csv_unreadable' => 'CSV 파일 \'{path}\'을(를) 읽을 수 없습니다: 파일이 존재하고 읽을 수 있는지 확인하세요',
    'err.csv_no_headers' => 'CSV 헤더를 읽을 수 없습니다: {path}',
    'err.csv_no_columns' => 'CSV 파일에 열이 없습니다: {path}',
    'err.dest_unwritable' => '대상 \'{path}\'을(를) 쓰기용으로 열 수 없습니다: 디렉터리가 존재하고 쓰기 가능한지 확인하세요',
    'err.export_buffer' => '내보내기 버퍼를 만들 수 없습니다',
    'err.csv_partial' => '{table}의 CSV 내보내기가 {expected}개 중 {written}개 행만 기록했습니다 — 내보내는 도중 테이블이 변경되었거나 드라이버가 페이징 범위를 무시했습니다. 불완전한 파일을 완전한 것으로 제시하지 않습니다',
    'err.sql_partial' => '{table}의 SQL 덤프가 {expected}개 중 {written}개 행만 기록했습니다 — 덤프 도중 테이블이 변경되었거나 드라이버가 페이징 범위를 무시했습니다. 불완전한 파일을 완전한 것으로 제시하지 않습니다',
    'err.table_unreadable' => '테이블을 찾을 수 없거나 읽을 수 없습니다: {table} ({message})',
    'err.dml_no_prepare' => '이 연결은 준비된 구문을 실행할 수 없습니다',
    'err.dml_refused' => '서버가 구문을 거부했습니다',
    'alert.connection_critical' => '연결 사용량이 위험 수준으로 높음',
    'alert.connection_elevated' => '연결 사용량이 높음',
    'alert.aborted_elevated' => '중단된 연결 비율이 높음',
    'alert.thread_elevated' => '실행 중인 스레드 수가 많음',
    'alert.slow_query_time' => '느린 쿼리 시간이 {seconds}초로 설정됨',
    'alert.connections_at' => '연결이 최대치의 {pct}% ({connected}/{max})',
    'alert.connection_error_one' => '연결 오류 {count}건 감지됨',
    'alert.connection_error_other' => '연결 오류 {count}건 감지됨',
    'alert.threshold_ratio_connection_warning' => '연결 경고 임계값은 0.0에서 1.0 사이여야 합니다',
    'alert.threshold_ratio_connection_critical' => '연결 위험 임계값은 0.0에서 1.0 사이여야 합니다',
    'alert.threshold_ratio_thread_running' => '실행 중 스레드 임계값은 0.0에서 1.0 사이여야 합니다',
    'alert.threshold_aborted_rate' => '중단 비율 임계값은 0.0 이상이어야 합니다',
    'alert.threshold_slow_query' => '느린 쿼리 임계값은 0.0 이상이어야 합니다',
    'alert.threshold_connection_errors' => '연결 오류 임계값은 0 이상이어야 합니다',
    'history.err_mkdir' => '기록 디렉터리를 만들 수 없습니다: {dir}',
    'history.err_chmod' => '기록 저장소 파일을 보호할 수 없습니다: {path} (모드 {mode})',
    'history.err_unusable' => '기록 저장소를 사용할 수 없습니다: {error} — 기록 파일을 삭제하거나 권한을 수정해 복구하세요.',
    'query.cancelled' => '비동기 쿼리가 취소되었습니다',
    'tx.unknown' => '알 수 없는 명령 {command} — :tx 는 트랜잭션을 시작, 커밋 또는 롤백합니다',
    'tx.async_refusal' => ':tx는 비동기 연결에 고정되어 있습니다 — 자리 첨부자가 포함된 문장은 그 연결을 사용할 수 없습니다. 먼저 트랜잭션을 커밇하거나 롤백하거나, 비동기 :tx가 열려 있지 않은 상태에서 바인딩된 문장을 실행하세요.',
    'tx.already_open' => '트랜잭션이 이미 열려 있습니다 — :tx commit 또는 :tx rollback',
    'tx.no_tx' => '열린 트랜잭션이 없습니다 — :tx 로 시작하세요',
    'tx.opened' => '트랜잭션이 시작되었습니다 — :tx commit 또는 :tx rollback 까지 문이 함께 실행됩니다',
    'tx.committed' => '트랜잭션이 커밋되었습니다',
    'tx.rolled_back' => '트랜잭션이 롤백되었습니다',
    'tx.arm_rollback' => 'ROLLBACK 은 BEGIN 이후 모든 변경을 버립니다 — 실행 키를 다시 눌러 확인하세요',
    'tx.failed' => '트랜잭션 명령 실패: {message}',
    'history.none' => '읽을 데이터 없음 — 상태 기록은 MySQL 계열 세션만 저장합니다 (--history 로 활성화)',
    'history.empty' => '최근 {minutes}분 샘플 없음 — 추세에는 샘플이 최소 두 개 필요',
    'history.unreadable' => '기록 저장소 읽을 수 없음: {message}',
    'history.status' => '기록 추세 — 최근 {minutes}분 {samples}행',
    'query.timed_out' => '비동기 쿼리가 {seconds}초 후 시간 초과되었습니다',
    'reports.err_meta_missing' => '보고서 메타데이터 파일을 찾을 수 없습니다: {path}',
    'reports.err_meta_read' => '보고서 메타데이터 파일을 읽지 못했습니다: {path}',
    'reports.err_not_in_catalog' => '카탈로그에서 보고서를 찾을 수 없습니다: {name}',
    'reports.err_view_unavailable' => '이 서버에서 사용할 수 없는 뷰입니다: {name}',
    'reports.err_loading' => '보고서 로드 오류: {error}',
    'variables.err_meta_missing' => '변수 메타데이터 파일을 찾을 수 없습니다: {path}',
    'variables.err_meta_read' => '변수 메타데이터 파일을 읽지 못했습니다: {path}',
    'resilience.statement_timeout_default' => '구문 실행 시간이 초과되었습니다',
    'resilience.statement_timeout_after' => '구문 실행이 {seconds}초 후 시간 초과되었습니다',
    'variables.err_prepare' => '이 연결에서 구문을 준비할 수 없습니다',
    'variables.err_not_editable' => '편집할 수 없는 변수입니다',
    'variables.err_persist_mariadb' => '영구 저장에는 MariaDB 11.1+가 필요합니다 — 이 서버는 SET PERSIST를 구현하지 않습니다.',
    'variables.err_persist_mysql' => '영구 저장에는 MySQL 8.0.16+가 필요합니다 — 이 서버는 SET PERSIST를 구현하지 않습니다.',
    'conn.err_empty_user_mysql' => 'ReactMysqlConnection: 사용자 이름이 비어 있음 — 추측한 "root" 신원으로 MySQL에 접속하는 것을 거부합니다. 사용자를 명시하세요',
    'conn.err_empty_user_pg' => 'ReactPostgresConnection: 사용자 이름이 비어 있음 — 추측한 "postgres" 신원으로 PostgreSQL에 접속하는 것을 거부합니다. 사용자를 명시하세요',
    'conn.err_sslmode_unrecognised' => 'ReactPostgresConnection: 인식할 수 없는 sslmode "{mode}"; 다음 중 하나여야 합니다: {allowed} — 오타를 조용히 버리면 평문을 허용하는 "prefer"로 다운그레이드됩니다',
    'store.err_read' => '연결 파일을 읽을 수 없습니다: {path} (삭제하거나 권한을 수정해 복구하세요)',
    'store.err_json' => '연결 파일이 올바른 JSON이 아닙니다 ({error}): {path}',
    'store.err_shape' => '연결 파일은 "connections" 맵이 있는 JSON 객체여야 합니다: {path}',
    'store.err_connections_type' => '"connections" 값은 이름 -> 설정 형태의 JSON 객체여야 합니다: {path}',
    'store.err_unknown' => '알 수 없는 연결 \'{name}\' — 저장된 연결: {saved}',
    'store.none' => '(없음)',
    'store.err_pass_env_unset' => '연결 \'{name}\'은(는) 비밀번호를 ${var}에서 읽습니다 — 접속 전에 내보내세요',
    'store.err_mkdir' => '연결 디렉터리를 만들 수 없습니다: {dir}',
    'store.err_write' => '연결 파일을 쓸 수 없습니다: {path}',
    'store.err_replace' => '연결 파일을 교체할 수 없습니다: {path}',
    'store.err_entry_type' => '연결 \'{name}\'은(는) 설정의 JSON 객체여야 합니다',
    'store.err_plaintext_pass' => '연결 \'{name}\'이(가) 평문 \'pass\'를 저장합니다 — connections.json에는 비밀 정보를 저장하지 않습니다. "pass-env": "VAR_NAME"으로 바꾸세요',
    'store.err_unknown_setting' => '연결 \'{name}\'에 알 수 없는 설정 \'{field}\'이(가) 있습니다 — 허용: {allowed}',
    'store.err_setting_type' => '연결 \'{name}\'의 설정 \'{field}\'은(는) 문자열 또는 숫자여야 합니다',
    'store.err_setting_empty' => '연결 \'{name}\'의 설정 \'{field}\'은(는) 비워 둘 수 없습니다',
    'store.err_needs_driver' => '연결 \'{name}\'에는 \'driver\'가 필요합니다',
    'store.err_driver' => '연결 \'{name}\'이(가) 지원되지 않는 드라이버 \'{driver}\'을(를) 사용합니다 — 다음 중 선택: {allowed}',
    'store.err_port' => '연결 \'{name}\'의 설정 \'port\'는 숫자여야 합니다',
    'store.err_pass_env' => '연결 \'{name}\'의 설정 \'pass-env\'는 환경 변수 이름이어야 합니다',
    'store.err_name' => '잘못된 연결 이름 \'{name}\' — 문자, 숫자, 점, 대시, 밑줄을 사용하세요 (1-64자)',
    'store.err_secure' => '{path}을(를) 보호할 수 없습니다 (모드 {mode})',
    'db.err_dsn_semicolon' => '데이터베이스 호스트와 이름에는 \';\'를 포함할 수 없습니다 — PDO DSN 옵션 구분자입니다',
    'db.err_unknown_pg_ssl' => '알 수 없는 PostgreSQL ssl-mode: {mode}',
    'db.err_unknown_mysql_ssl' => '알 수 없는 MySQL ssl-mode: {mode}',
    'db.err_pg_driver' => 'PostgreSQL 커넥터로 PostgreSQL이 아닌 드라이버에 연결할 수 없습니다',
    'db.err_mysql_driver' => 'MySQL 커넥터는 mysql 드라이버만 허용합니다 (\'{driver}\' 수신)',
    'db.err_reconnect' => '연결 오류 후 재연결에 실패했습니다: {error}',
    'db.err_quote_no_connection' => '연결 없이는 인용할 수 없습니다',
    'dml.err_key_required' => '행 키가 필요합니다: 둘 이상의 행에 영향을 줄 수 있는 구문을 거부합니다',
    'dml.err_key_null' => '키 열 {column}이(가) NULL입니다: 행을 지정할 수 없습니다',
    'dml.err_empty_table' => '테이블 이름은 비워 둘 수 없습니다',
    'dml.err_empty_column' => '열 이름은 비워 둘 수 없습니다',
    'dml.err_empty_key_column' => '키 열 이름은 비워 둘 수 없습니다',
    'status.already_saved' => '이미 저장됨 ({count})',
    'status.not_in_favorites' => '즐겨찾기에 없음 ({count})',
    'status.gtid_mariadb' => 'GTID_MODE를 사용할 수 없습니다: MariaDB에는 gtid_mode 변수가 없습니다.',
    'status.gtid_version' => 'GTID_MODE에는 MySQL 5.7.6 이상이 필요합니다 (서버: {version}).',
    'caption.blocks_hit' => '블록 히트',
    'caption.blocks_read' => '블록 읽기',
    'caption.buffer_pool_read_reqs' => '버퍼 풀 읽기 요청',
    'caption.buffer_pool_usage' => '버퍼 풀 사용량',
    'caption.buffer_pool_write_reqs' => '버퍼 풀 쓰기 요청',
    'caption.bytes_in' => '수신 바이트',
    'caption.bytes_out' => '송신 바이트',
    'caption.cache_hit_rate' => '캐시 적중률',
    'caption.commits' => '커밋',
    'caption.connections' => '연결',
    'caption.deadlocks' => '교착 상태',
    'caption.disk_reads_not_from_pool' => '디스크 읽기 (풀 외)',
    'caption.disk_write_requests' => '디스크 쓰기 요청',
    'caption.doublewrite_writes' => '더블라이트 쓰기',
    'caption.innodb_disk_reads' => 'InnoDB 디스크 읽기',
    'caption.innodb_disk_writes' => 'InnoDB 디스크 쓰기',
    'caption.insert_buffer' => '삽입 버퍼',
    'caption.pages_created' => '생성된 페이지',
    'caption.pages_flushed' => '플러시된 페이지',
    'caption.pages_read' => '읽은 페이지',
    'caption.read_ahead' => '선행 읽기',
    'caption.redo_log_bytes_written' => '리두 로그 기록 바이트',
    'caption.redo_log_writes' => '리두 로그 쓰기',
    'caption.rollbacks' => '롤백',
    'caption.row_lock_time' => '행 잠금 시간',
    'caption.row_lock_waits' => '행 잠금 대기',
    'caption.shared_buffers' => '공유 버퍼',
    'caption.sql_statements' => 'SQL 구문',
    'caption.table_open_cache' => '테이블 오픈 캐시',
    'caption.temp_bytes' => '임시 바이트',
    'caption.temp_files' => '임시 파일',
    'caption.transactions' => '트랜잭션',
    'caption.tuples_fetched' => '가져온 튜플',
    'caption.tuples_returned' => '반환된 튜플',
    'caption.traffic' => '트래픽',
    'caption.key_efficiency' => '키 효율',
    'caption.selects_per_second' => '초당 SELECT',
    'caption.innodb_buffer_usage' => 'InnoDB 버퍼 사용량',
    'caption.innodb_reads_per_second' => 'InnoDB 초당 읽기',
    'caption.innodb_writes_per_second' => 'InnoDB 초당 쓰기',
    'widget.tip.bytes_in' => '수신 트래픽: 총 {Bytes_received} 바이트',
    'widget.tip.bytes_out' => '송신 트래픽: 총 {Bytes_sent} 바이트',
    'widget.tip.client_connections' => '클라이언트 연결: {Threads_connected}',
    'widget.tip.connections_level' => '연결 수준 대비 max_connections',
    'widget.tip.table_open_cache' => '테이블 오픈 캐시 적중률',
    'widget.tip.sql_statements' => 'SQL 구문 비율: select / insert / update / delete / create / alter / drop',
    'widget.tip.buffer_pool_usage' => 'InnoDB 버퍼 풀 사용률 (바이트 기준)',
    'widget.tip.buffer_pool_read_reqs' => 'InnoDB 버퍼 풀 초당 읽기 요청',
    'widget.tip.buffer_pool_write_reqs' => 'InnoDB 버퍼 풀 초당 쓰기 요청',
    'widget.tip.disk_reads_not_from_pool' => 'InnoDB 버퍼 풀의 초당 디스크 읽기',
    'widget.tip.innodb_disk_writes' => 'InnoDB 초당 디스크 쓰기 데이터 바이트',
    'widget.tip.disk_write_requests' => 'InnoDB 데이터 파일 초당 쓰기 요청',
    'widget.tip.innodb_disk_reads' => 'InnoDB 초당 디스크 읽기 데이터 바이트',
    'widget.tip.row_lock_waits' => 'InnoDB 초당 행 잠금 대기',
    'widget.tip.row_lock_time' => 'InnoDB 초당 행 잠금 시간 (밀리초)',
    'widget.tip.pages_flushed' => 'InnoDB 초당 플러시 페이지',
    'widget.tip.pages_created' => 'InnoDB 초당 생성 페이지',
    'widget.tip.pages_read' => 'InnoDB 초당 읽은 페이지',
    'widget.tip.insert_buffer' => 'InnoDB 삽입 버퍼 크기 (페이지)',
    'widget.tip.read_ahead' => 'InnoDB 버퍼 풀 초당 선행 읽기',
    'widget.tip.redo_log_bytes_written' => 'InnoDB 초당 리두 로그 기록 바이트',
    'widget.tip.redo_log_writes' => 'InnoDB 초당 리두 로그 쓰기',
    'widget.tip.doublewrite_writes' => 'InnoDB 초당 더블라이트 쓰기',
    'widget.tip.alter_rate' => 'ALTER 명령 비율 (모든 Com_alter_*)',
    'widget.tip.create_rate' => 'CREATE 명령 비율 (모든 Com_create_*)',
    'widget.tip.drop_rate' => 'DROP 명령 비율 (모든 Com_drop_*)',
    'widget.tip.select_rate' => 'SELECT 비율',
    'widget.tip.insert_rate' => 'INSERT 비율',
    'widget.tip.update_rate' => 'UPDATE 비율',
    'widget.tip.delete_rate' => 'DELETE 비율',
    'widget.tip.tuples_fetched_total' => 'DB에서 가져온 행: 총 {tup_fetched}',
    'widget.tip.tuples_fetched_rate' => '행 가져오기 비율',
    'widget.tip.tuples_returned_total' => '클라이언트에 반환된 행: 총 {tup_returned}',
    'widget.tip.tuples_returned_rate' => '행 반환 비율',
    'widget.tip.blocks_read_total' => '읽은 디스크 블록: 총 {blks_read}',
    'widget.tip.blocks_hit_total' => '버퍼 캐시 적중: 총 {blks_hit}',
    'widget.tip.active_backends' => '활성 백엔드: {numbackends}',
    'widget.tip.transaction_rates' => '트랜잭션 비율: 커밋 / 롤백',
    'widget.tip.commit_rate' => '트랜잭션 커밋 비율',
    'widget.tip.rollback_rate' => '트랜잭션 롤백 비율',
    'widget.tip.tuple_insert_rate' => '튜플 삽입 비율',
    'widget.tip.tuple_update_rate' => '튜플 업데이트 비율',
    'widget.tip.tuple_delete_rate' => '튜플 삭제 비율',
    'widget.tip.deadlock_rate' => '교착 상태 비율',
    'widget.tip.shared_buffers' => 'PostgreSQL shared_buffers 설정 (버퍼 풀 크기)',
    'widget.tip.cache_hit_rate' => '버퍼 캐시 적중률: blks_hit / (blks_hit + blks_read)',
    'widget.tip.temp_files' => '임시 파일 생성 비율',
    'widget.tip.temp_bytes' => '초당 임시 파일에 기록된 바이트',
    'dash.data_written' => '데이터 기록 {kb} kB/s',
    'dash.writes_ops' => '쓰기 {n} ops/s',
    'dash.log_written' => '로그 기록 {kb} kB/s',
    'dash.read_reqs' => '읽기 요청 {n} 페이지/초',
    'dash.write_reqs' => '쓰기 요청 {n} 페이지/초',
    'dash.disk_reads' => '디스크 읽기 {n} /초',
    'metrics.busy_proxy' => '사용 중 프록시 {pct}%',
    'metrics.cpu_load' => 'CPU 부하 {load}',
    'metrics.no_samples' => '아직 샘플 없음',
    'metrics.connections_count' => '연결 {count}개',
    'metrics.traffic_rate' => '{kb} kb/s',
    'metrics.server_metrics' => '서버 지표',
    'explain.query_block' => '쿼리 블록 #{id} (비용: {cost})',
    'variables.footer_tree' => '[j/k] 트리',
    'variables.footer_rows' => '[j/k] 행',
    'variables.footer_categories' => '[c] 카테고리',
    'variables.footer_edit' => '[Enter/e] 편집 (동적)',
    'variables.footer_rw_filter' => '[w] rw 필터',
    'variables.footer_search' => '[s] 검색',
    'variables.footer_back' => '[q] 뒤로',
    'srv.title' => '서버 상태',
    'srv.features' => '기능',
    'srv.stored_programs' => '저장 프로그램',
    'srv.directories' => '디렉터리',
    'srv.data_directory' => '데이터 디렉터리',
    'srv.temp_directory' => '임시 디렉터리',
    'srv.log_directory' => '로그 디렉터리',
    'srv.pid_file' => 'PID 파일',
    'srv.tls_active' => 'TLS 활성',
    'srv.tls_cipher' => 'TLS 암호',
    'srv.tls_version' => 'TLS 버전',
    'srv.ssl_support' => 'SSL 지원',
    'srv.ssl_ca' => 'SSL CA',
    'srv.ssl_cert' => 'SSL 인증서',
    'srv.ssl_key' => 'SSL 키',
    'srv.tls_secure' => 'TLS / 보안 연결',
    'srv.replication' => '복제',
    'srv.repl_denied' => '권한 부족 (REPLICATION CLIENT)',
    'srv.repl_error' => '복제 상태 접근 오류',
    'srv.not_configured' => '구성되지 않음',
    'srv.channel' => '채널',
    'srv.source_host' => '소스 호스트',
    'srv.source_port' => '소스 포트',
    'srv.replica_io' => '복제본 IO 실행 중',
    'srv.replica_sql' => '복제본 SQL 실행 중',
    'srv.seconds_behind' => '소스 대비 지연 초',
    'srv.relay_log_file' => '릴레이 로그 파일',
    'srv.relay_pos' => '릴레이 위치',
    'srv.repl_channel_title' => '복제 › {channel}',
    'srv.default' => '기본값',
    'srv.firewall' => '방화벽',
    'srv.mysql_firewall' => 'MySQL 방화벽',
    'srv.caught_up' => '0초 (따라잡음)',
    'srv.host' => '호스트',
    'srv.socket' => '소켓',
    'srv.port' => '포트',
    'srv.version' => '버전',
    'srv.uptime' => '가동 시간',
    'srv.running_since' => '가동 시작',
    'srv.unknown' => '알 수 없음',
    'srv.server_information' => '서버 정보',
    'perf.tab_easy_setup' => '간편 설정',
    'perf.tab_instruments' => '계측기',
    'perf.tab_consumers' => '컨슈머',
    'perf.tab_actors' => '액터',
    'perf.tab_objects' => '객체',
    'perf.tab_threads' => '스레드',
    'perf.tab_options' => '옵션',
    'perf.title' => 'Performance Schema',
    'perf.read_only' => '[읽기 전용]',
    'perf.nothing_to_commit' => '커밋할 내용 없음',
    'perf.commit_planning_failed' => '커밋 계획 실패: {error}',
    'perf.err_prepare' => '구문 준비 실패: {sql}',
    'perf.committed_one' => '{count}개 구문 커밋됨',
    'perf.committed_other' => '{count}개 구문 커밋됨',
    'perf.applied_one' => '{label} 적용됨 — {count}개 구문',
    'perf.applied_other' => '{label} 적용됨 — {count}개 구문',
    'perf.commit_failed' => '{label}이(가) {total}개 중 {position}번째 구문에서 실패했습니다: {error} — 이전 구문은 적용되었으며 서버 상태가 부분적입니다.',
    'perf.err_access_denied' => '액세스 거부됨: 필요한 권한 없음',
    'perf.err_not_enabled' => 'Performance Schema가 활성화되지 않았습니다',
    'perf.err_cannot_connect' => '데이터베이스에 연결할 수 없습니다',
    'perf.state_fully' => '완전 활성화',
    'perf.state_default' => '기본 설정',
    'perf.state_custom' => '사용자 지정 설정',
    'perf.state_disabled' => '비활성화',
    'perf.state_unknown' => '알 수 없음',
    'perf.current_state' => '현재 상태: {state}',
    'perf.readonly_note' => '(읽기 전용 모드 - 수정 권한 없음)',
    'perf.keys_hint' => '"[" 키 Performance Schema 전체 활성화   "]" 키 비활성화   "." 키 기본값으로 재설정',
    'perf.default_instruments' => '기본 계측기: stage/%, statement/%, wait/%',
    'perf.default_consumers' => '기본 컨슈머: events_statements_history, events_waits_history 등',
    'perf.none_instruments' => '(사용 가능한 계측기 없음)',
    'perf.none_consumers' => '(사용 가능한 컨슈머 없음)',
    'perf.none_actors' => '(구성된 액터 없음)',
    'perf.none_objects' => '(구성된 객체 규칙 없음)',
    'perf.none_threads' => '(사용 가능한 스레드 없음)',
    'perf.total_instruments_one' => '합계: 계측기 {count}개',
    'perf.total_instruments_other' => '합계: 계측기 {count}개',
    'perf.total_consumers_one' => '합계: 컨슈머 {count}개',
    'perf.total_consumers_other' => '합계: 컨슈머 {count}개',
    'perf.total_actors_one' => '합계: 액터 {count}개',
    'perf.total_actors_other' => '합계: 액터 {count}개',
    'perf.total_objects_one' => '합계: 객체 규칙 {count}개',
    'perf.total_objects_other' => '합계: 객체 규칙 {count}개',
    'perf.total_threads_one' => '합계: 스레드 {count}개',
    'perf.total_threads_other' => '합계: 스레드 {count}개',
    'perf.col_thread_id' => '스레드 ID',
    'perf.col_name' => '이름',
    'perf.col_type' => '유형',
    'perf.col_user' => '사용자',
    'perf.timer_options' => '타이머 옵션',
    'perf.none_timers' => '(사용 가능한 타이머 없음 - 읽기 전용)',
    'perf.col_timer_name' => '타이머 이름',
    'perf.col_implementation' => '구현',
    'perf.col_scale_factor' => '배율',
    'perf.timer_readonly_note' => '타이머 구성은 읽기 전용입니다 (서버 빌드에 의해 결정됨)',
    'perf.footer_nav' => '[j/k] 이동  [Space] 전환',
    'perf.footer_actions' => '  [c] 커밋 준비 ([y] 실행)  [r] 되돌리기',
    'perf.footer_back' => '  [q] 뒤로',
    'perf.pending_one' => '대기 중: 변경 {count}건',
    'perf.pending_other' => '대기 중: 변경 {count}건',
    'cli.err_not_tty' => '이 런처는 대화형 터미널을 구동하므로 파이프로 ANSI를 출력하는 것을 거부합니다 (종료 코드 2) — pty에서 실행하거나 (예: script -qec \'candy-sql app.sqlite\' /dev/null) 라이브러리 코드에서 헤드리스로 렌더링하세요 (ResultTable::renderPlain()).',
    'cli.history_disabled' => '기록 저장이 비활성화됨 ({path}): {error}',
    'cli.tls_sync' => 'ssl-mode \'{mode}\'은(는) 검증된 TLS를 요구합니다 — ReactPHP 관리 전송은 이를 지원할 수 없으므로 관리 실시간 새로 고침이 비활성화되고 쿼리/테이블 로드는 TLS 연결에서 동기식으로 실행됩니다.',
    'cli.no_connection_selected' => '선택된 연결이 없습니다 — 경로, DSN 또는 --connect=<name>을 지정하세요',
    'cli.usage_line' => '사용법: candy-sql [OPTIONS] [path-or-dsn]',
    'cli.usage_help_line' => '       candy-sql --help   # 전체 사용법 정보',
    'cli.tip_saved_connections' => '       팁: 이름 있는 연결을 {path}에 저장하고 --connect=<name>으로 실행하세요.',
    'help.summary' => 'candy-sql - SQLite, MySQL, PostgreSQL용 터미널 SQL 클라이언트',
    'help.usage' => '사용법
  candy-sql [OPTIONS] [path-or-dsn]',
    'help.arguments' => '인수
  path-or-dsn
    SQLite 데이터베이스 파일 경로. 예: app.sqlite
    또는 DSN 문자열. 예:  mysql://user:pass@localhost:3306/dbname

  모두 생략하면: 저장된 연결이 있는 대화형 터미널에서는 선택기가
  이를 보여 주고, 그렇지 않으면 짧은 사용법 줄을 출력한 뒤 상태 2
  (잘못된 호출)로 종료합니다. 이 전체 화면은 --help 로 확인하세요.',
    'help.options' => '옵션
  --help, -h
    이 도움말 화면을 표시합니다.

  --version, -V
    버전 번호를 표시합니다.

  --connect=<name>
    저장된 연결 파일에서 지정한 이름의 항목에 연결합니다
    ($XDG_CONFIG_HOME/candy-sql/connections.json, 기본값은
    $HOME/.config/candy-sql/connections.json). 명시적인 연결 인수와는
    함께 쓸 수 없습니다. 비밀번호는 디스크에 저장되지 않습니다. 항목은
    "pass-env" 로 비밀 변수 이름을 지정하고, 그 변수는 연결 시점에
    읽습니다. 아래 저장된 연결(SAVED CONNECTIONS)을 참조하세요.',
    'help.option_dsn' => '  --dsn=<dsn>
    전체 DSN 연결 문자열.
    형식: <driver>://<user>:<pass>@<host>:<port>/<dbname>[?ssl-mode=<mode>]
    예:
      mysql://root:secret@localhost:3306/mydb?ssl-mode=require
      pgsql://postgres:pass@db.example.com:5432/production
      sqlite:///var/data/app.sqlite
      sqlite://:memory:',
    'help.option_params' => '  --driver=<driver>
  --db=<dbname>
  --host=<host>
  --port=<port>
  --user=<user>
  --pass=<pass>
  --ssl-mode=<mode>
    개별 연결 매개변수 (--driver 와 --db 를 제외하면 모두 선택 사항).
    --driver 는 sqlite, mysql, pgsql 중 하나여야 합니다
    --ssl-mode 의 MySQL 기본값은 "prefer" 입니다. "require" 와 "verify_*" 는
    서버 인증서 검증이 포함된 TLS 를 강제합니다. CA 신뢰는 서버 측이나
    my.cnf 로 설정해야 합니다(README 참조). 이러한 검증 모드에서는 평문을
    허용하는 ReactPHP 전송이 거부되고, 쿼리는 TLS 연결 위에서 동기식으로
    실행되며 관리 라이브 새로 고침은 꺼집니다(시작 알림과 앱 상태 줄이
    이를 알려 줍니다).
    비밀번호가 프로세스 명령줄(ps 에 보임)에 남지 않도록 --pass= 보다
    CANDY_SQL_PASS 를 사용하세요.',
    'help.examples' => '예제
  # SQLite (기본 — 경로만 또는 DSN)
  candy-sql app.sqlite
  candy-sql sqlite:///var/data/app.sqlite
  candy-sql sqlite://:memory:

  # DSN 으로 MySQL
  candy-sql mysql://root:secret@localhost:3306/mydb
  candy-sql --dsn=mysql://root:secret@localhost:3306/mydb

  # 개별 플래그로 MySQL
  CANDY_SQL_PASS=secret candy-sql --driver=mysql --host=localhost --port=3306 --user=root --db=mydb

  # PostgreSQL
  candy-sql pgsql://postgres:pass@db.example.com:5432/mydb
  candy-sql --driver=pgsql --host=db.example.com --port=5432 --user=postgres --pass=pass --db=mydb',
    'help.saved_intro' => '저장된 연결
  이름 있는 서버를 한 번 나열해 두면 이후 바로 연결할 수 있습니다:

    $HOME/.config/candy-sql/connections.json  (디렉터리 0700, 파일 0600)',
    'help.saved_fields' => '  필드: driver (sqlite|mysql|pgsql), host, port, user, db, ssl-mode,
  pass-env. 그 밖의 필드는 거부되며 평문 "pass" 필드는 항상 거부됩니다.
  대신 pass-env 가 변수를 가리키게 하세요. 대화형 터미널에서 인수 없이
  실행하면 이 항목들을 선택기로 보여 주며, --connect=<name> 은 하나에
  직접 연결합니다.',
    'help.editing' => '편집
  TABLE 미리 보기의 Rows 창은 편집 가능한 그리드입니다. h/l(또는 ←/→)로
  셀 커서를 옮기고, 세 가지 키 조합으로 데이터를 바꿉니다. 각각 정확한
  문장을 상태 줄에 보여 주며 Enter 로 확정하기 전에는 아무것도 쓰지 않습니다:

    e   커서 아래의 셀 편집 (Ctrl+N 은 NULL 설정)
    o   행 삽입 (Enter 로 열을 차례로 이동. 빈 입력은 해당 열을 DEFAULT 로
        두고, Ctrl+N 은 NULL 을 저장)
    D   커서 아래의 행 삭제

  행은 전체 PRIMARY KEY 로만 지정됩니다. 기본 키가 없는 테이블,
  NULL/바이너리 키, 바이너리 셀, 모든 쿼리 결과는 이름 있는 상태 줄과 함께
  거부됩니다. 값은 바인딩된 매개변수이며, 각 쓰기는 정확히 한 행만
  건드리지 않으면 롤백되는 트랜잭션에서 실행됩니다(이미 있는 값을 쓰는
  UPDATE 는 변경 없음으로 보고됩니다). Esc 는 열린 편집 줄을 취소합니다.',
    'help.editing_readonly' => '  --read-only
    세션 동안 편집 키를 끕니다. 실수를 막아 주지만 Query 창의 문장은
    거르지 않습니다. 확실히 막으려면 읽기 전용 데이터베이스 사용자로
    연결하세요.',
    'help.history' => '기록
  기본적으로 모든 관리 폴링 스냅샷은 오프라인 감사 기록으로
  $HOME/.candy-sql/history.db (디렉터리 0700 / 파일 0600)에 저장됩니다.
  앱의 Dashboard 와 Reports 페이지는 이 파일을 읽지 않고 실행 중인
  서버에 질의합니다.',
    'help.history_flags' => '  --no-history
    기록을 완전히 끕니다 (디스크에 아무것도 쓰지 않음).

  --history=<path>
    스냅샷을 기본 위치 대신 <path> 에 저장합니다.',
    'help.keyboard' => '키보드 단축키 (TUI)
  Tab          창 사이로 포커스 순환 (Tables → Rows → Query → Admin)
  ↑ / ↓        목록 행 이동 (또는 j/k) — Tables 창에서는 이동이 로컬에서만
               이루어지며 미리 보기를 가져오지 않음
  /            (Tables 창) 테이블 이름에 대한 실시간 필터 줄을 엽니다. 글자는
               덧붙이고, ↑/↓ 는 커서를 옮기고, Enter 는 확정 후 로드, Backspace 는
               수정, Esc 는 취소 후 지움
  Enter        선택한 테이블의 행 로드
  Space        선택한 테이블의 행 로드 (Enter 의 별칭)
  PgDn / PgUp  (Tables/Rows 창, 테이블 미리 보기에서) 미리 보기를 100행 창 단위로
               넘김 — 탐색 상한이 페이지 크기가 되었음
  Ctrl+Enter   현재 쿼리 실행
  Ctrl+R       현재 쿼리 실행
  Ctrl+E       현재 쿼리 실행
  EXPLAIN …    (Query 편집기, 선두 키워드) 입력한 EXPLAIN 은 ExplainView 를 거칩니다.
               Rows 창은 평평한 공급자 그리드가 아니라 색으로 구분된 계획 트리를
               보여 주며, ANALYZE 수정자는 제거됩니다. 검사기는 검사 대상을
               실행하지 않습니다
  e / o / D    (Rows 창, 테이블 미리 보기) 셀 편집 / 행 삽입 /
               행 삭제 — 편집(EDITING) 참조. h/l 은 셀 커서 이동
  Ctrl+Space   캐럿 위치에서 완성 (Query 편집기): SQL 키워드, FROM/JOIN/INTO/UPDATE
               뒤의 테이블 이름, 문맥에 맞는 열(WHERE/SELECT/ORDER BY, `alias.` /
               `table.` 한정, INSERT INTO t (...) 목록)을 로드된 스키마에서 가져옵니다.
               후보가 하나면 완성, 공통 접두사는 앞으로 진행, 그 외에는 상태 줄에
               후보를 나열
  Ctrl+F       현재 쿼리를 즐겨찾기 목록에 추가 (세션 상태만 — 어느 창에도
               표시되지 않으며 저장되지 않음)
  Ctrl+Shift+F 현재 쿼리를 즐겨찾기 목록에서 제거
  1-8          관리 창으로 이동 (Admin 창에 포커스가 있을 때만)
  q            Tables/Rows 창에서 종료. Admin 에서는 Tables 로 복귀
  x            (Tables/Rows, 실시간 결과) 현재 행을 CSV 경로로 내보내기 —
               Enter 로 확정할 때까지 덮어쓰기 거부가 유지됨
  i            (Tables/Rows) CSV 파일을 이름 있는 테이블로 가져오기
  Ctrl+S       어느 창에서든 실시간 결과/미리 보기를 CSV 로 내보내기
  Esc          Tables/Rows 창에서 종료. 열린 Admin 대화 상자를 취소
  Backspace    커서 앞의 문자 삭제 (Query 편집기)',
    'help.see_also' => '참고
  https://github.com/sugarcraft/candy-sql',
];
