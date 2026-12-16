<?php
/**
 * VuFeedback API: one handler for every route in.
 *
 *   Plain HTML site:  feedback.php?action=<op>
 *   WordPress:        wp-admin/admin-ajax.php?action=vufeedback&op=<op>
 *                     (feedback.php also works on WordPress: it loads WordPress
 *                     first, so both routes read the same storage)
 *
 * Ops (POST JSON, or GET for list / file):
 *   list                     -> all pins              (client key)
 *   add     {pin}            -> create pin            (client key)
 *   reply   {id,author,text} -> add a reply           (client key)
 *   status  {id,status}      -> change status         (admin key)
 *   delete  {id}             -> remove pin            (admin key)
 *   upload  multipart: id, author, files[]            (client key)
 *   file    ?f=<fileid>      -> view or download an attachment (client key)
 *   unattach {id,file}       -> remove an attachment  (admin key)
 *   round_finished {page_url} -> tell the CRM a review round is done (client key)
 *
 * The key is sent as header X-Feedback-Key or ?key=.
 *
 * Two storage worlds share this handler. On a plain HTML site everything is a
 * file and the statuses are open|progress|resolved, exactly as in 1.5.0. On
 * WordPress the comments live in their own tables (storage.php), the statuses
 * are the four CRM words (with_the_team|needs_your_answer|done_please_check|
 * wont_do), and when the hub is connected (hub.php) each new comment and reply
 * is queued for the CRM, which then owns the status.
 */

require_once __DIR__ . '/storage.php';

const VUFB_MAX_TEXT   = 4000;
const VUFB_WP_STATUSES = ['with_the_team', 'needs_your_answer', 'done_please_check', 'wont_do'];

const VUFB_MAX_FILE   = 25 * 1024 * 1024;   // per file; php.ini upload_max_filesize/post_max_size also apply
const VUFB_ALLOWED_EXT = ['jpg','jpeg','png','gif','webp','svg','pdf','doc','docx','xls','xlsx','ppt','pptx','txt','md','rtf','csv','zip','mp4','mov','ai','eps','psd','indd','sketch','fig'];
const VUFB_INLINE_MIME = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','pdf'=>'application/pdf'];

/**
 * Attachments folder.
 *
 * @return string
 */
function vufb_files_dir() {
	return VUFB_DATA_DIR . '/files';
}

function vufb_clean($v, $max = VUFB_MAX_TEXT) {
    $v = is_string($v) ? trim($v) : '';
    return mb_substr($v, 0, $max);
}
function vufb_load() {
    return vufb_pins();
}
function vufb_save(callable $mutate) {
    $result = vufb_save_pins($mutate);
    if ($result instanceof RuntimeException) { http_response_code(500); echo json_encode(['error' => $result->getMessage()]); exit; }
    return $result;
}
function vufb_find_index(array $pins, $id) {
    foreach ($pins as $i => $p) if ($p['id'] === $id) return $i;
    return -1;
}

/**
 * Handle one API request and exit.
 *
 * @param string $action      The op.
 * @param string $html_review Plain-HTML fallback client key.
 * @param string $html_admin  Plain-HTML fallback admin key.
 * @return void
 */
function vufb_run_api( $action, $html_review = '', $html_admin = '' ) {
	$conf      = vufb_config();
	$review    = '' !== $conf['review_key'] ? $conf['review_key'] : $html_review;
	$admin_key = '' !== $conf['admin_key'] ? $conf['admin_key'] : $html_admin;

	if ($action !== 'file') header('Content-Type: application/json; charset=utf-8');
	// Never cached. WP Engine overrides this for plugin files, which is why the
	// widget also adds a unique value to every read and WordPress uses admin-ajax.
	header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
	header('Pragma: no-cache');
	header('X-Robots-Tag: noindex');

	$key = $_SERVER['HTTP_X_FEEDBACK_KEY'] ?? ($_GET['key'] ?? '');
	$key = is_string($key) ? $key : '';
	// No keys configured, or no key sent: nothing is allowed. (hash_equals('', '') is true.)
	if ($admin_key === '' || $review === '') { http_response_code(503); echo json_encode(['error' => 'not configured']); exit; }
	$isAdmin  = $key !== '' && hash_equals($admin_key, $key);
	$isReview = $isAdmin || ($key !== '' && hash_equals($review, $key));

	if (!$isReview) { http_response_code(403); echo json_encode(['error' => 'forbidden']); exit; }

	$body = json_decode(file_get_contents('php://input'), true) ?: [];
	// WordPress adds slashes to request data; undo that when it is loaded.
	$get  = function_exists('wp_unslash') ? wp_unslash($_GET) : $_GET;
	$post = function_exists('wp_unslash') ? wp_unslash($_POST) : $_POST;
	define('VUFB_FILES_DIR', vufb_files_dir());

	// Finish a file-copy upgrade before serving (admin_init may not have run yet).
	if (vufb_using_db() && function_exists('vufb_hub_maybe_install')) {
		vufb_hub_maybe_install();
	}

	// WordPress uses the tables once migrate is done; a plain HTML site uses files.
	// The hub only ever runs on WordPress, and only when the three constants are set.
	$db  = vufb_using_db() && vufb_hub_tables_ready() && (bool) get_option('vufeedback_pins_migrated');
	$hub = $db && function_exists('vufb_hub_connected') && vufb_hub_connected();

	// Slack (WordPress only): post any summary that's waiting, in case cron is late.
	if (function_exists('vufb_slack_flush')) vufb_slack_flush();

	switch ($action) {

	case 'list':
	    echo json_encode(['pins' => vufb_load(), 'admin' => $isAdmin, 'hub' => $hub]);
	    break;

	case 'add':
	    $p = $body['pin'] ?? [];
	    $text = vufb_clean($p['text'] ?? '');
	    if ($text === '') { http_response_code(422); echo json_encode(['error' => 'empty']); exit; }
	    $type     = in_array($p['type'] ?? '', ['bug','change','question']) ? $p['type'] : 'change';
	    $priority = in_array($p['priority'] ?? '', ['low','normal','high']) ? $p['priority'] : 'normal';

	    if ($db) {
	        // WordPress: a UUID comment in the tables, queued for the CRM if the hub is on.
	        $page_path = vufb_clean($p['page'] ?? '', 500);
	        $page_url  = function_exists('home_url') ? home_url($page_path) : $page_path;
	        $qid       = function_exists('url_to_postid') ? (int) url_to_postid($page_url) : 0;
	        $product   = ($qid && function_exists('is_product') && function_exists('get_post_type') && get_post_type($qid) === 'product') ? 1 : 0;
	        $docX = (int)($p['docX'] ?? 0); $docY = (int)($p['docY'] ?? 0);
	        $now  = gmdate('Y-m-d H:i:s');
	        $uuid = wp_generate_uuid4();
	        $create_event = $hub ? wp_generate_uuid4() : null;

	        $fields = [
	            'pin_uuid'          => $uuid,
	            'page_url'          => $page_url,
	            'page_path'         => $page_path,
	            'title'             => vufb_clean($p['title'] ?? '', 200),
	            'author'            => vufb_clean($p['author'] ?? 'Anonymous', 80),
	            'type'              => $type,
	            'priority'          => $priority,
	            'body'              => $text,
	            'selector'          => vufb_clean($p['selector'] ?? '', 600),
	            'snippet'           => vufb_clean($p['snippet'] ?? '', 160),
	            'rx'                => (float)($p['rx'] ?? 0.5),
	            'ry'                => (float)($p['ry'] ?? 0.5),
	            'doc_x'             => $docX,
	            'doc_y'             => $docY,
	            'viewport'          => vufb_clean($p['viewport'] ?? '', 40),
	            'offset_xy'         => $docX . ',' . $docY,
	            'ua'                => vufb_clean($p['ua'] ?? '', 300),
	            'queried_object_id' => $qid ?: null,
	            'is_product'        => $product,
	            'status'            => 'with_the_team',
	            'public_id'         => null,
	            'create_event_id'   => $create_event,
	            'hub_eligible'      => $hub ? 1 : 0,
	            'attachments'       => '[]',
	            'created_at'        => $now,
	            'updated_at'        => $now,
	        ];
	        vufb_table_insert_pin($fields);
	        $row = vufb_table_get_pin($uuid);
	        $pin = vufb_table_shape($row, []);
	        echo json_encode(['pin' => $pin]);

	        // Queue the CRM event only after the comment is safely saved.
	        // Files chosen with the comment arrive on the following upload, so
	        // hold amend.created until that upload lands (or the hold times out).
	        if ($hub) {
	            $email = (function_exists('is_user_logged_in') && is_user_logged_in()) ? wp_get_current_user()->user_email : null;
	            $shot  = is_string($p['screenshot'] ?? null) ? $p['screenshot'] : '';
	            if (!empty($body['files_pending'])) {
	                vufb_hub_hold_created($uuid, $create_event, $email, $shot);
	            } else {
	                vufb_hub_enqueue_created($row, $email, $create_event, $shot);
	            }
	            vufb_hub_schedule_drain();
	        }
	        if (!$hub && function_exists('vufb_slack_notify')) vufb_slack_notify('comment', $pin['author'], $pin['page'], $pin['text'], $isAdmin);
	        break;
	    }

	    // Plain HTML: files, as in 1.5.0.
	    $pin = [
	        'id'       => bin2hex(random_bytes(5)),
	        'created'  => gmdate('c'),
	        'status'   => 'open',
	        'page'     => vufb_clean($p['page'] ?? '', 300),
	        'title'    => vufb_clean($p['title'] ?? '', 200),
	        'author'   => vufb_clean($p['author'] ?? 'Anonymous', 80),
	        'type'     => $type,
	        'priority' => $priority,
	        'text'     => $text,
	        'selector' => vufb_clean($p['selector'] ?? '', 600),
	        'rx'       => (float)($p['rx'] ?? 0.5),
	        'ry'       => (float)($p['ry'] ?? 0.5),
	        'docX'     => (int)($p['docX'] ?? 0),
	        'docY'     => (int)($p['docY'] ?? 0),
	        'snippet'  => vufb_clean($p['snippet'] ?? '', 160),
	        'viewport' => vufb_clean($p['viewport'] ?? '', 40),
	        'ua'       => vufb_clean($p['ua'] ?? '', 300),
	        'replies'  => [],
	        'attachments' => [],
	    ];
	    vufb_save(function (&$pins) use ($pin) { $pins[] = $pin; });
	    echo json_encode(['pin' => $pin]);
	    if (function_exists('vufb_slack_notify')) vufb_slack_notify('comment', $pin['author'], $pin['page'], $pin['text'], $isAdmin);
	    break;

	case 'reply':
	    $author = vufb_clean($body['author'] ?? 'Anonymous', 80);
	    $text   = vufb_clean($body['text'] ?? '');
	    $confirming = !empty($body['confirming']);

	    if ($db) {
	        $id = vufb_clean($body['id'] ?? '', 64);
	        if ($text === '' && $confirming) $text = 'This looks right';
	        $files_pending = !empty($body['files_pending']);
	        if ($text === '' && !$files_pending) { http_response_code(422); echo json_encode(['error' => 'empty']); exit; }
	        $row = vufb_table_get_pin($id);
	        if (!$row) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	        $reply_event = ((int)$row['hub_eligible'] && $hub) ? wp_generate_uuid4() : null;
	        vufb_table_add_reply($id, ['direction' => 'up', 'body' => $text, 'confirming' => $confirming ? 1 : 0, 'author' => $author, 'event_id' => $reply_event]);
	        $pin = vufb_table_shape(vufb_table_get_pin($id));
	        echo json_encode(['pin' => $pin]);
	        if ($reply_event) {
	            $email = (function_exists('is_user_logged_in') && is_user_logged_in()) ? wp_get_current_user()->user_email : null;
	            if ($files_pending) {
	                vufb_hub_hold_replied($id, $reply_event, $text, $author, $confirming, $email);
	            } else {
	                vufb_hub_enqueue_replied($row, $text, $author, $confirming, $email, $reply_event);
	            }
	            vufb_hub_schedule_drain();
	        }
	        if (!$hub && function_exists('vufb_slack_notify')) vufb_slack_notify('reply', $author, $pin['page'], $text, $isAdmin);
	        break;
	    }

	    $id = vufb_clean($body['id'] ?? '', 20);
	    $reply = ['author' => $author, 'text' => $text, 'created' => gmdate('c')];
	    if ($reply['text'] === '') { http_response_code(422); echo json_encode(['error' => 'empty']); exit; }
	    $pin = vufb_save(function (&$pins) use ($id, $reply) {
	        $i = vufb_find_index($pins, $id); if ($i < 0) return null;
	        $pins[$i]['replies'][] = $reply; return $pins[$i];
	    });
	    if (!$pin) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	    echo json_encode(['pin' => $pin]);
	    if (function_exists('vufb_slack_notify')) vufb_slack_notify('reply', $reply['author'], $pin['page'], $reply['text'], $isAdmin);
	    break;

	case 'status':
	    if (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'admin only']); exit; }

	    if ($db) {
	        // When the hub is on, the CRM owns the status; the site can't change it.
	        if ($hub) { http_response_code(403); echo json_encode(['error' => 'status is managed by the CRM']); exit; }
	        $id = vufb_clean($body['id'] ?? '', 64);
	        $status = in_array($body['status'] ?? '', VUFB_WP_STATUSES) ? $body['status'] : 'with_the_team';
	        if (!vufb_table_get_pin($id)) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	        vufb_table_update_pin($id, ['status' => $status]);
	        echo json_encode(['pin' => vufb_table_shape(vufb_table_get_pin($id))]);
	        break;
	    }

	    $id = vufb_clean($body['id'] ?? '', 20);
	    $status = in_array($body['status'] ?? '', ['open','progress','resolved']) ? $body['status'] : 'open';
	    $pin = vufb_save(function (&$pins) use ($id, $status) {
	        $i = vufb_find_index($pins, $id); if ($i < 0) return null;
	        $pins[$i]['status'] = $status; return $pins[$i];
	    });
	    if (!$pin) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	    echo json_encode(['pin' => $pin]);
	    break;

	case 'delete':
	    if (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'admin only']); exit; }

	    if ($db) {
	        $id  = vufb_clean($body['id'] ?? '', 64);
	        $row = vufb_table_get_pin($id);
	        if (!$row) { echo json_encode(['ok' => true]); break; }
	        // A comment the CRM already has can't be deleted here.
	        if ($hub && (!empty($row['public_id']) || vufb_table_create_delivered($row))) {
	            http_response_code(403); echo json_encode(['error' => 'this comment is in the CRM and cannot be deleted here']); exit;
	        }
	        foreach (json_decode($row['attachments'] ?: '[]', true) ?: [] as $a) {
	            if (!empty($a['id'])) @unlink(VUFB_FILES_DIR . '/' . $a['id']);
	        }
	        // Drop any create/reply events still waiting to go out.
	        global $wpdb;
	        $wpdb->delete(vufb_table_name('outbox'), ['pin_uuid' => $id, 'status' => 'pending']);
	        if (function_exists('vufb_hub_pending_clear')) vufb_hub_pending_clear($id);
	        vufb_table_delete_pin($id);
	        echo json_encode(['ok' => true]);
	        break;
	    }

	    $id = vufb_clean($body['id'] ?? '', 20);
	    vufb_save(function (&$pins) use ($id) {
	        foreach ($pins as $p) if ($p['id'] === $id) foreach ($p['attachments'] ?? [] as $a) @unlink(VUFB_FILES_DIR . '/' . $a['id']);
	        $pins = array_values(array_filter($pins, fn($p) => $p['id'] !== $id));
	    });
	    echo json_encode(['ok' => true]);
	    break;

	case 'round_finished':
	    // The reviewer has finished a pass; tell the CRM. Hub only; a no-op otherwise.
	    if (!$hub) { echo json_encode(['ok' => true]); break; }
	    $page = vufb_clean($body['page_url'] ?? ($body['page'] ?? ''), 500);
	    $page_url = (function_exists('home_url') && !preg_match('#^https?://#i', $page)) ? home_url($page) : $page;
	    $email = (function_exists('is_user_logged_in') && is_user_logged_in()) ? wp_get_current_user()->user_email : null;
	    $event = wp_generate_uuid4();
	    vufb_outbox_enqueue('amend.round_finished', null, vufb_hub_envelope_round_finished($page_url, $email, $event), $event);
	    vufb_hub_schedule_drain();
	    echo json_encode(['ok' => true]);
	    break;

	case 'upload':
	    $id = vufb_clean($post['id'] ?? '', 64);
	    $author = vufb_clean($post['author'] ?? 'Anonymous', 80);
	    if (empty($_FILES['files'])) { http_response_code(422); echo json_encode(['error' => 'no files (check post_max_size)']); exit; }
	    if (!is_dir(VUFB_FILES_DIR) && !@mkdir(VUFB_FILES_DIR, 0755, true)) { http_response_code(500); echo json_encode(['error' => 'attachments folder not writable']); exit; }
	    if (!is_file(VUFB_FILES_DIR . '/index.php')) { @file_put_contents(VUFB_FILES_DIR . '/index.php', "<?php\n// Silence is golden.\n"); }
	    $new = []; $rejected = [];
	    $f = $_FILES['files'];
	    $names = is_array($f['name']) ? $f['name'] : [$f['name']];
	    foreach ($names as $i => $name) {
	        $tmp = is_array($f['tmp_name']) ? $f['tmp_name'][$i] : $f['tmp_name'];
	        $err = is_array($f['error']) ? $f['error'][$i] : $f['error'];
	        $size = is_array($f['size']) ? $f['size'][$i] : $f['size'];
	        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	        if ($err !== UPLOAD_ERR_OK) { $rejected[] = $name . ' (upload error ' . $err . ')'; continue; }
	        if (!in_array($ext, VUFB_ALLOWED_EXT)) { $rejected[] = $name . ' (type not allowed)'; continue; }
	        if ($size > VUFB_MAX_FILE) { $rejected[] = $name . ' (over ' . (VUFB_MAX_FILE / 1048576) . ' MB)'; continue; }
	        $fid = bin2hex(random_bytes(8)) . '.' . $ext;
	        if (!move_uploaded_file($tmp, VUFB_FILES_DIR . '/' . $fid)) { $rejected[] = $name . ' (could not save)'; continue; }
	        $new[] = ['id' => $fid, 'name' => mb_substr(basename($name), 0, 150), 'size' => (int)$size, 'author' => $author, 'created' => gmdate('c')];
	    }
	    if ($db) {
	        $row = vufb_table_get_pin($id);
	        if (!$row) { foreach ($new as $a) @unlink(VUFB_FILES_DIR . '/' . $a['id']); http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	        $merged = array_merge(json_decode($row['attachments'] ?: '[]', true) ?: [], $new);
	        vufb_table_update_pin($id, ['attachments' => wp_json_encode($merged)]);
	        $fresh = vufb_table_get_pin($id);
	        echo json_encode(['pin' => vufb_table_shape($fresh), 'rejected' => $rejected]);
	        if ($hub && $fresh) {
	            $email = (function_exists('is_user_logged_in') && is_user_logged_in()) ? wp_get_current_user()->user_email : null;
	            vufb_hub_after_upload($fresh, $new, $email);
	            vufb_hub_schedule_drain();
	        }
	        break;
	    }
	    $pin = vufb_save(function (&$pins) use ($id, $new) {
	        $i = vufb_find_index($pins, $id); if ($i < 0) return null;
	        $pins[$i]['attachments'] = array_merge($pins[$i]['attachments'] ?? [], $new); return $pins[$i];
	    });
	    if (!$pin) { foreach ($new as $a) @unlink(VUFB_FILES_DIR . '/' . $a['id']); http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	    echo json_encode(['pin' => $pin, 'rejected' => $rejected]);
	    break;

	case 'file':
	    $fid = preg_replace('/[^a-z0-9.]/', '', $get['f'] ?? '');
	    $path = VUFB_FILES_DIR . '/' . $fid;
	    $meta = null;
	    foreach (vufb_load() as $p) foreach ($p['attachments'] ?? [] as $a) if ($a['id'] === $fid) $meta = $a;
	    if (!$meta || !is_file($path)) { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found'; exit; }
	    $ext = strtolower(pathinfo($fid, PATHINFO_EXTENSION));
	    $inline = isset(VUFB_INLINE_MIME[$ext]) && empty($get['dl']);
	    header('Content-Type: ' . ($inline ? VUFB_INLINE_MIME[$ext] : 'application/octet-stream'));
	    header('Content-Length: ' . filesize($path));
	    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $meta['name']) . '"');
	    header('X-Content-Type-Options: nosniff');
	    readfile($path);
	    exit;

	case 'unattach':
	    if (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'admin only']); exit; }
	    $fid = preg_replace('/[^a-z0-9.]/', '', $body['file'] ?? '');

	    if ($db) {
	        $id  = vufb_clean($body['id'] ?? '', 64);
	        $row = vufb_table_get_pin($id);
	        if (!$row) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	        $kept = array_values(array_filter(json_decode($row['attachments'] ?: '[]', true) ?: [], fn($a) => ($a['id'] ?? '') !== $fid));
	        vufb_table_update_pin($id, ['attachments' => wp_json_encode($kept)]);
	        @unlink(VUFB_FILES_DIR . '/' . $fid);
	        echo json_encode(['pin' => vufb_table_shape(vufb_table_get_pin($id))]);
	        break;
	    }

	    $id = vufb_clean($body['id'] ?? '', 20);
	    $pin = vufb_save(function (&$pins) use ($id, $fid) {
	        $i = vufb_find_index($pins, $id); if ($i < 0) return null;
	        $pins[$i]['attachments'] = array_values(array_filter($pins[$i]['attachments'] ?? [], fn($a) => $a['id'] !== $fid));
	        @unlink(VUFB_FILES_DIR . '/' . $fid); return $pins[$i];
	    });
	    if (!$pin) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
	    echo json_encode(['pin' => $pin]);
	    break;

	case 'hub_release':
	    // Upload failed after a comment or reply was saved: send that message without files.
	    if (!$hub) { echo json_encode(['ok' => true]); break; }
	    $id  = vufb_clean($body['id'] ?? '', 64);
	    $row = vufb_table_get_pin($id);
	    if ($row) {
	        while (vufb_hub_release_pending($row, [])) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile
	        }
	        vufb_hub_schedule_drain();
	    }
	    echo json_encode(['ok' => true]);
	    break;

	default:
	    http_response_code(400); echo json_encode(['error' => 'unknown action']);
	}
	exit;
}
