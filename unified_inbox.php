<?php

/**
 * Unified Inbox - Thunderbird-style multi-account inbox for Roundcube.
 *
 * Independent Roundcube plugin working alongside Gecka ident_switch without
 * modifying Gecka tables or Roundcube core files.
 *
 * @version 0.2.15
 * @license GPL-3.0-or-later
 */
require_once __DIR__ . '/lib/UnifiedInboxAccountProvider.php';
require_once __DIR__ . '/lib/UnifiedInboxCache.php';
require_once __DIR__ . '/lib/UnifiedInboxImapReader.php';
require_once __DIR__ . '/lib/UnifiedInboxMailer.php';

class unified_inbox extends rcube_plugin
{
    public $task = 'mail|settings';

    private const UNIFIED_FOLDERS = [
        'inbox'   => ['label' => 'folder_inbox',   'icon' => 'inbox'],
        'unread'  => ['label' => 'folder_unread',  'icon' => 'collection unread'],
        'flagged' => ['label' => 'folder_flagged', 'icon' => 'flagged'],
        'sent'    => ['label' => 'folder_sent',    'icon' => 'sent'],
        'trash'   => ['label' => 'folder_trash',   'icon' => 'trash'],
    ];

    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/', true);

        $skin_path = $this->local_skin_path();
        if (file_exists(__DIR__ . '/' . $skin_path . '/unified_inbox.css')) {
            $this->include_stylesheet($skin_path . '/unified_inbox.css');
        } else {
            $this->include_stylesheet('skins/elastic/unified_inbox.css');
        }

        $this->register_action('plugin.unified_inbox', [$this, 'action']);
        $this->register_action('plugin.unified_inbox_message', [$this, 'message_action']);
        $this->register_action('plugin.unified_inbox_pane', [$this, 'message_pane_action']);
        $this->register_action('plugin.unified_inbox_op', [$this, 'message_operation_action']);
        $this->register_action('plugin.unified_inbox_reply', [$this, 'reply_action']);
        $this->register_action('plugin.unified_inbox_prefs', [$this, 'preferences_action']);
        $this->register_action('plugin.unified_inbox_save', [$this, 'save_preferences']);

        $this->add_hook('render_page', [$this, 'integrate_gecka_switcher']);
        if (rcmail::get_instance()->task === 'settings') {
            $this->add_hook('settings_actions', [$this, 'settings_actions']);
        }
    }

    /** Add Unified Inbox to Gecka ident_switch 5.x selector across all mail task views. */
    public function integrate_gecka_switcher($args)
    {
        if (rcmail::get_instance()->task === 'mail') {
            $this->include_script('skins/elastic/unified_inbox.js');
        }
        return $args;
    }

    /** Add a native Roundcube Settings navigation entry. */
    public function settings_actions($args)
    {
        $args['actions'][] = [
            'action' => 'plugin.unified_inbox_prefs',
            'class'  => 'unified-inbox',
            'label'  => 'settings',
            'title'  => 'settings',
            'domain' => 'unified_inbox',
        ];
        return $args;
    }

    public function action()
    {
        $this->send_plugin_page('Unified Inbox', true);
    }

    public function preferences_action()
    {
        $this->send_plugin_page($this->gettext('settings'), false);
    }

    public function message_action()
    {
        $this->send_plugin_page('Unified Inbox', true);
    }

    /** Ajax endpoint returning only the message reading pane HTML so the list stays scrolled in place. */
    public function message_pane_action()
    {
        $rc = rcmail::get_instance();
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);
        $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_GET);
        $mailbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_GET)) ?: 'INBOX';
        $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_GET);
        $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_GET));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_GET));
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_GET);
        $search_query = trim((string) rcube_utils::get_input_value('_q', rcube_utils::INPUT_GET));
        $load_images = (int) rcube_utils::get_input_value('_load_images', rcube_utils::INPUT_GET) === 1;

        $account = $this->find_selected_account($accounts, $selected, $account_key);
        if (!$account || $uid < 1) {
            http_response_code(404);
            echo json_encode([
                'ok'   => false,
                'html' => '<div class="header"><span class="header-title">Error</span></div>'
                    . '<div class="content frame-content"><div class="ui-alert">' . rcube::Q($this->gettext('message_unavailable')) . '</div></div>',
            ]);
            exit;
        }

        $filter_qs = '&amp;_folder=' . rawurlencode($folder)
            . ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '')
            . ($search_query !== '' ? '&amp;_q=' . rawurlencode($search_query) : '');

        $pane_html = $this->render_message_pane(
            $rc,
            $account,
            $uid,
            $mailbox,
            $folder,
            $page,
            $filter_account,
            $filter_qs,
            $load_images
        );

        echo json_encode(['ok' => true, 'html' => $pane_html]);
        exit;
    }

    /** Phase 4: Reply / Reply All using the originating account identity and SMTP server. */
    public function reply_action()
    {
        $rc = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$rc->check_request()) {
                $rc->output->show_message('invalidrequest', 'error');
                $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
                return;
            }

            $provider = new UnifiedInboxAccountProvider($rc);
            $accounts = $provider->get_accounts();
            $selected = $this->selected_accounts($accounts);
            $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_POST);
            $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
            $mbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST)) ?: 'INBOX';
            $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_POST));
            $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));
            $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_POST);
            $search_query = trim((string) rcube_utils::get_input_value('_q', rcube_utils::INPUT_POST));
            $identity_id = (int) rcube_utils::get_input_value('_identity_id', rcube_utils::INPUT_POST);

            $account = $this->find_selected_account($accounts, $selected, $account_key);
            if (!$account) {
                $rc->output->show_message($this->gettext('account_unavailable'), 'error');
                $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_folder' => $folder, '_page' => $page]);
                return;
            }

            // Validate the selected identity strictly against the logged-in user's Roundcube identities.
            $identities = $provider->get_identities($account);
            $chosen_identity = null;
            foreach ($identities as $ident) {
                if ((int) $ident['identity_id'] === $identity_id) {
                    $chosen_identity = $ident;
                    break;
                }
            }
            if ($chosen_identity === null && $identities) {
                $chosen_identity = $identities[0];
            }

            // If the selected identity belongs to a specific Gecka account, send via its SMTP settings.
            $send_account = $account;
            if ($chosen_identity !== null && !empty($chosen_identity['identity_id'])) {
                foreach ($accounts as $cand_acc) {
                    if ((int) ($cand_acc['iid'] ?? 0) === (int) $chosen_identity['identity_id']) {
                        $send_account = $cand_acc;
                        break;
                    }
                }
            }

            try {
                $mailer = new UnifiedInboxMailer($rc, $send_account);
                $mailer->send_reply([
                    'to'          => (string) rcube_utils::get_input_value('_to', rcube_utils::INPUT_POST),
                    'cc'          => (string) rcube_utils::get_input_value('_cc', rcube_utils::INPUT_POST),
                    'subject'     => (string) rcube_utils::get_input_value('_subject', rcube_utils::INPUT_POST),
                    'body'        => (string) rcube_utils::get_input_value('_body', rcube_utils::INPUT_POST),
                    'is_html'     => (int) rcube_utils::get_input_value('_is_html', rcube_utils::INPUT_POST) === 1,
                    'in_reply_to' => (string) rcube_utils::get_input_value('_in_reply_to', rcube_utils::INPUT_POST),
                    'references'  => (string) rcube_utils::get_input_value('_references', rcube_utils::INPUT_POST),
                    'from_email'  => $chosen_identity['email'] ?? $account['email'],
                    'from_name'   => $chosen_identity['name'] ?? $account['identity_name'],
                    'reply_to'    => $chosen_identity['reply_to'] ?? '',
                ]);

                $this->cache()->invalidate_account($account_key);
                $rc->output->show_message($this->gettext('reply_sent'), 'confirmation');
                $redirect = [
                    '_task'    => 'mail',
                    '_action'  => 'plugin.unified_inbox',
                    '_folder'  => $folder,
                    '_page'    => $page,
                    '_account' => $account_key,
                    '_mbox'    => $mbox,
                    '_uid'     => $uid,
                ];
                if ($filter_account !== '') {
                    $redirect['_filter_account'] = $filter_account;
                }
                if ($search_query !== '') {
                    $redirect['_q'] = $search_query;
                }
                $rc->output->redirect($redirect);
                return;
            } catch (Throwable $e) {
                rcube::raise_error([
                    'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                    'message' => 'Unified Inbox reply failed: ' . $e->getMessage(),
                ], true, false);
                $rc->output->show_message($e->getMessage(), 'error');
            }
        }

        // Load Roundcube's bundled TinyMCE editor so the reply box matches Roundcube Compose.
        if (defined('INSTALL_PATH')) {
            $tinymce_dir = INSTALL_PATH . 'program/js/tinymce';
            $has_min_theme = file_exists($tinymce_dir . '/themes/silver/theme.min.js');
            $has_raw_theme = file_exists($tinymce_dir . '/themes/silver/theme.js');
            if (file_exists($tinymce_dir . '/tinymce.min.js') && ($has_min_theme || $has_raw_theme)) {
                $rc->output->include_script('tinymce/tinymce.min.js');
                $tinymce_base = '';
                if (method_exists($rc->output, 'asset_url')) {
                    $asset = (string) $rc->output->asset_url('program/js/tinymce');
                    $tinymce_base = (string) preg_replace('/[?#].*$/', '', $asset);
                }
                if ($tinymce_base === '') {
                    $tinymce_base = 'program/js/tinymce';
                }
                $rc->output->set_env('unified_tinymce_base', rtrim($tinymce_base, '/'));
                $rc->output->set_env('unified_tinymce_suffix', $has_min_theme ? '.min' : '');
            }
        }

        $this->send_plugin_page('Unified Inbox - Reply', true);
    }

    /** Phase 3: Execute mark read/unread, flag/unflag, move, or delete on originating IMAP server. */
    public function message_operation_action()
    {
        $rc = rcmail::get_instance();
        $is_ajax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || (int) rcube_utils::get_input_value('_ajax', rcube_utils::INPUT_POST) === 1;

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$rc->check_request()) {
            if ($is_ajax) {
                header('Content-Type: application/json; charset=UTF-8');
                http_response_code(403);
                echo json_encode(['ok' => false, 'message' => 'Invalid request token.']);
                exit;
            }
            $rc->output->show_message('invalidrequest', 'error');
            $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
            return;
        }

        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);
        $account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_POST);
        $uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_POST);
        $mailbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_POST)) ?: 'INBOX';
        $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_POST));
        $op = (string) rcube_utils::get_input_value('_op', rcube_utils::INPUT_POST);
        $target_mbox = trim((string) rcube_utils::get_input_value('_target_mbox', rcube_utils::INPUT_POST));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST));
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_POST);

        $account = $this->find_selected_account($accounts, $selected, $account_key);
        if (!$account || $uid < 1) {
            if ($is_ajax) {
                header('Content-Type: application/json; charset=UTF-8');
                http_response_code(404);
                echo json_encode(['ok' => false, 'message' => $this->gettext('message_unavailable')]);
                exit;
            }
            $rc->output->show_message($this->gettext('message_unavailable'), 'error');
            $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox', '_folder' => $folder, '_page' => $page]);
            return;
        }

        $keep_selection = true;
        $status_msg = '';
        $status_err = '';
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            switch ($op) {
                case 'mark_read':
                    $reader->set_message_flag($uid, $mailbox, 'SEEN', true);
                    $status_msg = $this->gettext('marked_read');
                    break;
                case 'mark_unread':
                    $reader->set_message_flag($uid, $mailbox, 'SEEN', false);
                    $status_msg = $this->gettext('marked_unread');
                    break;
                case 'flag':
                    $reader->set_message_flag($uid, $mailbox, 'FLAGGED', true);
                    $status_msg = $this->gettext('flagged');
                    break;
                case 'unflag':
                    $reader->set_message_flag($uid, $mailbox, 'FLAGGED', false);
                    $status_msg = $this->gettext('unflagged');
                    break;
                case 'move':
                    if ($target_mbox === '') {
                        throw new InvalidArgumentException('Target folder is required.');
                    }
                    $reader->move_message($uid, $mailbox, $target_mbox);
                    $keep_selection = false;
                    $status_msg = $this->gettext('moved_ok');
                    break;
                case 'delete':
                    $reader->delete_message($uid, $mailbox);
                    $keep_selection = false;
                    $status_msg = $this->gettext('deleted_ok');
                    break;
                default:
                    throw new InvalidArgumentException('Unsupported operation.');
            }

            $this->cache()->invalidate_account($account_key);
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'Unified Inbox operation failed: ' . $e->getMessage(),
            ], true, false);
            $status_err = $e->getMessage();
        }

        if ($is_ajax && in_array($op, ['mark_read', 'mark_unread', 'flag', 'unflag'], true)) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            if ($status_err !== '') {
                http_response_code(500);
                echo json_encode(['ok' => false, 'message' => $status_err]);
                exit;
            }
            $filter_qs = '&amp;_folder=' . rawurlencode($folder)
                . ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '');
            $pane_html = $this->render_message_pane(
                $rc,
                $account,
                $uid,
                $mailbox,
                $folder,
                $page,
                $filter_account,
                $filter_qs,
                false
            );
            echo json_encode([
                'ok'      => true,
                'op'      => $op,
                'message' => $status_msg,
                'html'    => $pane_html,
            ]);
            exit;
        }

        if ($status_err !== '') {
            $rc->output->show_message($status_err, 'error');
        } elseif ($status_msg !== '') {
            $rc->output->show_message($status_msg, 'confirmation');
        }

        $redirect = [
            '_task'   => 'mail',
            '_action' => 'plugin.unified_inbox',
            '_folder' => $folder,
            '_page'   => $page,
        ];
        if ($filter_account !== '') {
            $redirect['_filter_account'] = $filter_account;
        }
        if ($keep_selection) {
            $redirect['_account'] = $account_key;
            $redirect['_mbox'] = $mailbox;
            $redirect['_uid'] = $uid;
        }
        $rc->output->redirect($redirect);
    }

    private function send_plugin_page(string $title, bool $use_elastic_shell): void
    {
        $rc = rcmail::get_instance();
        $this->register_handler('plugin.unified_inbox_body', [$this, 'page_body']);
        $this->register_handler('plugin.body', [$this, 'page_body']);
        $rc->output->set_pagetitle($title);

        if ($use_elastic_shell && $this->has_elastic_template($rc)) {
            $rc->output->send('unified_inbox.unified_inbox');
            return;
        }
        $rc->output->send('plugin');
    }

    private function has_elastic_template(rcmail $rc): bool
    {
        $skin = (string) $rc->config->get('skin', 'elastic');
        if (file_exists(__DIR__ . '/skins/' . $skin . '/templates/unified_inbox.html')) {
            return true;
        }
        $extends = (array) ($rc->output->get_env('skin_extends') ?? []);
        foreach ($extends as $parent_skin) {
            if (file_exists(__DIR__ . '/skins/' . $parent_skin . '/templates/unified_inbox.html')) {
                return true;
            }
        }
        return file_exists(__DIR__ . '/skins/elastic/templates/unified_inbox.html')
            && stripos($skin, 'elastic') !== false;
    }

    /** Save selected account keys to this Roundcube user's preferences. */
    public function save_preferences()
    {
        $rc = rcmail::get_instance();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$rc->check_request()) {
            $rc->output->show_message('invalidrequest', 'error');
            $rc->output->redirect(['_task' => 'settings', '_action' => 'plugin.unified_inbox_prefs']);
            return;
        }

        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $valid = [];
        foreach ($accounts as $account) {
            $valid[$account['key']] = true;
        }

        $posted = rcube_utils::get_input_value('_accounts', rcube_utils::INPUT_POST);
        $selected = [];
        if (is_array($posted)) {
            foreach ($posted as $key) {
                $key = (string) $key;
                if (isset($valid[$key])) {
                    $selected[] = $key;
                }
            }
        }

        $prefs = $rc->user->get_prefs();
        $prefs['unified_inbox_accounts'] = array_values(array_unique($selected));
        $rc->user->save_prefs($prefs);
        $this->cache()->invalidate_all();

        $return_to = rcube_utils::get_input_value('_return', rcube_utils::INPUT_POST);
        if ($return_to === 'settings') {
            $rc->output->redirect(['_task' => 'settings', '_action' => 'plugin.unified_inbox_prefs']);
            return;
        }
        $rc->output->redirect(['_task' => 'mail', '_action' => 'plugin.unified_inbox']);
    }

    /** Roundcube built-in plugin template content handler. */
    public function page_body($attrib = [])
    {
        $rc = rcmail::get_instance();
        if ($rc->task === 'settings' || $rc->action === 'plugin.unified_inbox_prefs') {
            return $this->render_preferences();
        }
        return $this->render_mail_workspace($rc->action === 'plugin.unified_inbox_reply');
    }

    private function cache(): UnifiedInboxCache
    {
        $ttl = (int) rcmail::get_instance()->config->get('unified_inbox_cache_ttl', 60);
        return new UnifiedInboxCache($ttl);
    }

    private function normalize_unified_folder(string $folder): string
    {
        $key = strtolower(trim($folder));
        return isset(self::UNIFIED_FOLDERS[$key]) ? $key : 'inbox';
    }

    private function selected_accounts(array $accounts): array
    {
        $prefs = rcmail::get_instance()->user->get_prefs();
        $saved = $prefs['unified_inbox_accounts'] ?? null;
        if (!is_array($saved)) {
            $saved = array_column($accounts, 'key');
        }
        return array_values(array_intersect($saved, array_column($accounts, 'key')));
    }

    private function find_selected_account(array $accounts, array $selected, string $account_key): ?array
    {
        if ($account_key === '' || !in_array($account_key, $selected, true)) {
            return null;
        }
        foreach ($accounts as $account) {
            if ($account['key'] === $account_key) {
                return $account;
            }
        }
        return null;
    }

    private function render_preferences(): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);

        $html = '<div id="unified-inbox" class="boxcontent">';
        $html .= '<h2>' . rcube::Q($this->gettext('settings')) . '</h2>';
        $html .= '<p class="hint">' . rcube::Q($this->gettext('settings_intro')) . '</p>';

        if (!$accounts) {
            $html .= '<p class="ui-alert">' . rcube::Q($this->gettext('no_accounts')) . '</p>';
        } else {
            $html .= '<form method="post" action="./?_task=settings&amp;_action=plugin.unified_inbox_save">';
            $html .= '<input type="hidden" name="_token" value="' . rcube::Q($rc->get_request_token()) . '">';
            $html .= '<input type="hidden" name="_return" value="settings">';
            $html .= '<div class="unified-toolbar-actions">';
            $html .= '<button type="button" class="btn btn-secondary btn-sm button" id="unified-select-all">' . rcube::Q($this->gettext('select_all')) . '</button> ';
            $html .= '<button type="button" class="btn btn-secondary btn-sm button" id="unified-select-none">' . rcube::Q($this->gettext('deselect_all')) . '</button>';
            $html .= '</div>';
            $html .= '<div class="unified-account-list">';
            foreach ($accounts as $account) {
                $checked = in_array($account['key'], $selected, true) ? ' checked="checked"' : '';
                $html .= '<label><input type="checkbox" name="_accounts[]" value="' . rcube::Q($account['key']) . '"' . $checked . '> '
                    . '<strong>' . rcube::Q($account['label']) . '</strong> '
                    . '<span class="hint">(' . rcube::Q($account['email']) . ' — ' . rcube::Q($account['host']) . ':' . (int) $account['port'] . ')</span></label>';
            }
            $html .= '</div>';
            $html .= '<p><button type="submit" class="btn btn-primary button mainaction">' . rcube::Q($this->gettext('save_selection')) . '</button> ';
            $html .= '<a class="btn btn-secondary button" href="./?_task=mail&amp;_action=plugin.unified_inbox">' . rcube::Q($this->gettext('open_unified_inbox')) . '</a></p>';
            $html .= '</form>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Render the integrated Roundcube Elastic 3-column mail layout:
     * #layout-sidebar (Gecka switcher + Unified Folders + account filter)
     * #layout-list (search + Elastic message listing + pagination)
     * #layout-content (Elastic toolbar + message reader or reply composer)
     */
    private function render_mail_workspace(bool $is_reply_view = false): string
    {
        $rc = rcmail::get_instance();
        $accounts = (new UnifiedInboxAccountProvider($rc))->get_accounts();
        $selected = $this->selected_accounts($accounts);

        $folder = $this->normalize_unified_folder((string) rcube_utils::get_input_value('_folder', rcube_utils::INPUT_GET));
        $page = max(1, (int) rcube_utils::get_input_value('_page', rcube_utils::INPUT_GET));
        $selected_account_key = (string) rcube_utils::get_input_value('_account', rcube_utils::INPUT_GET);
        $selected_mbox = trim((string) rcube_utils::get_input_value('_mbox', rcube_utils::INPUT_GET)) ?: 'INBOX';
        $selected_uid = (int) rcube_utils::get_input_value('_uid', rcube_utils::INPUT_GET);
        $load_images = (int) rcube_utils::get_input_value('_load_images', rcube_utils::INPUT_GET) === 1;
        $filter_account = (string) rcube_utils::get_input_value('_filter_account', rcube_utils::INPUT_GET);
        $search_query = trim((string) rcube_utils::get_input_value('_q', rcube_utils::INPUT_GET));
        $force_refresh = (int) rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_GET) === 1;
        $reply_all = (int) rcube_utils::get_input_value('_all', rcube_utils::INPUT_GET) === 1;

        $per_page = max(10, min(100, (int) $rc->config->get('unified_inbox_per_page', 50)));
        $fetch_limit = ($page * $per_page) + $per_page;
        $cache = $this->cache();
        if ($force_refresh) {
            $cache->invalidate_all();
        }

        $messages = [];
        $errors = [];
        $account_by_key = [];

        foreach ($accounts as $account) {
            $account_by_key[$account['key']] = $account;
            if (!in_array($account['key'], $selected, true)) {
                continue;
            }
            if ($filter_account !== '' && $filter_account !== $account['key']) {
                continue;
            }

            try {
                $cached = $force_refresh ? null : $cache->get($account['key'], $folder, $fetch_limit);
                if (is_array($cached)) {
                    $account_messages = $cached;
                } else {
                    $reader = new UnifiedInboxImapReader($rc, $account);
                    $account_messages = $reader->latest_headers($fetch_limit, $folder);
                    $cache->set($account['key'], $folder, $fetch_limit, $account_messages);
                }
                $messages = array_merge($messages, $account_messages);
            } catch (Throwable $e) {
                $errors[] = $account['label'] . ': ' . $this->gettext('account_unavailable');
                rcube::raise_error([
                    'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                    'message' => 'Unified Inbox account read failed: ' . $e->getMessage(),
                ], true, false);
            }
        }

        if ($search_query !== '') {
            $needle = function_exists('mb_strtolower') ? mb_strtolower($search_query) : strtolower($search_query);
            $messages = array_values(array_filter($messages, static function (array $m) use ($needle): bool {
                $hay = ($m['subject'] ?? '') . ' ' . ($m['from'] ?? '') . ' ' . ($m['account'] ?? '');
                $lower = function_exists('mb_strtolower') ? mb_strtolower($hay) : strtolower($hay);
                return strpos($lower, $needle) !== false;
            }));
        }

        usort($messages, static function ($a, $b) {
            return $b['timestamp'] <=> $a['timestamp'];
        });

        // Compute unread counts per virtual folder across selected accounts.
        $folder_unread_count = 0;
        foreach ($messages as $m) {
            if (empty($m['seen'])) {
                $folder_unread_count++;
            }
        }

        $total_loaded = count($messages);
        $messages = array_slice($messages, ($page - 1) * $per_page, $per_page);

        $selected_message = null;
        if ($selected_uid > 0 && isset($account_by_key[$selected_account_key])
            && in_array($selected_account_key, $selected, true)) {
            foreach ($messages as $candidate) {
                if ($candidate['account_key'] === $selected_account_key
                    && (int) $candidate['uid'] === $selected_uid
                    && $candidate['folder'] === $selected_mbox) {
                    $selected_message = $candidate;
                    break;
                }
            }
            if (!$selected_message) {
                $selected_message = ['account_key' => $selected_account_key, 'uid' => $selected_uid, 'folder' => $selected_mbox];
            }
        }

        $filter_qs = '&amp;_folder=' . rawurlencode($folder)
            . ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '')
            . ($search_query !== '' ? '&amp;_q=' . rawurlencode($search_query) : '');

        $folder_title = $this->gettext(self::UNIFIED_FOLDERS[$folder]['label']);

        // 1. Left Sidebar (#layout-sidebar) matching Elastic's mail.html
        $html = '<div id="layout-sidebar" class="listbox unified-elastic-sidebar" role="navigation" aria-label="Unified folders">';
        $html .= '<div class="header">';
        $html .= '<a class="button icon back-list-button" href="#back"><span class="inner">Back</span></a>';
        // Gecka ident_switch locates .header-title.username in Elastic and replaces it with #ident-switch-wrapper.
        $html .= '<span class="header-title username">' . rcube::Q($rc->user->get_username()) . '</span>';
        $html .= '<a class="button icon settings sidebar-menu" href="./?_task=settings&amp;_action=plugin.unified_inbox_prefs" title="' . rcube::Q($this->gettext('choose_accounts')) . '"><span class="inner">' . rcube::Q($this->gettext('choose_accounts')) . '</span></a>';
        $html .= '</div>';
        $html .= '<div id="folderlist-content" class="scroller">';
        $html .= '<div id="mailboxlist-container"><ul id="mailboxlist" class="treelist listing folderlist">';
        foreach (self::UNIFIED_FOLDERS as $fkey => $fmeta) {
            $active = $folder === $fkey ? ' selected' : '';
            $furl = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . $fkey;
            $badge = '';
            if (($fkey === 'inbox' || $fkey === 'unread') && $folder === $fkey && $folder_unread_count > 0) {
                $badge = '<span class="unreadcount">' . $folder_unread_count . '</span>';
            }
            $html .= '<li class="mailbox ' . $fmeta['icon'] . $active . ($badge !== '' ? ' unread' : '') . '"><a href="' . $furl . '">'
                . rcube::Q($this->gettext($fmeta['label'])) . $badge . '</a></li>';
        }
        $html .= '</ul></div>';
        $html .= '</div></div>';

        // 2. Message List Column (#layout-list) matching Elastic's mail.html
        $list_selected = $selected_message ? '' : ' selected';
        $html .= '<div id="layout-list" class="listbox unified-elastic-list' . $list_selected . '">';
        $html .= '<div id="messagelist-header" class="header">';
        $html .= '<a class="button icon task-menu-button" href="#menu"><span class="inner">Menu</span></a>';
        $html .= '<a class="button icon back-sidebar-button folders" href="#sidebar"><span class="inner">Folders</span></a>';
        $html .= '<span class="header-title">' . rcube::Q($folder_title) . '</span>';
        $html .= '<a class="button icon toolbar-button refresh" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_refresh=1' . $filter_qs . '" title="' . rcube::Q($this->gettext('refresh')) . '"><span class="inner">' . rcube::Q($this->gettext('refresh')) . '</span></a>';
        $html .= '</div>';

        $html .= '<div class="unified-searchbar">';
        $html .= '<form method="get" action="./" class="unified-search-form" role="search">';
        $html .= '<input type="hidden" name="_task" value="mail">';
        $html .= '<input type="hidden" name="_action" value="plugin.unified_inbox">';
        $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
        $html .= '<span class="unified-search-icon" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>'
            . '</span>';
        $html .= '<input type="search" name="_q" value="' . rcube::Q($search_query) . '" placeholder="' . rcube::Q($this->gettext('search_placeholder')) . '">';
        if ($search_query !== '') {
            $html .= '<a class="unified-search-clear" title="' . rcube::Q($this->gettext('clear_filters')) . '" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_folder=' . $folder . '">'
                . '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                . '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>'
                . '</a>';
        }
        $html .= '<button type="submit" class="unified-search-submit" title="' . rcube::Q($this->gettext('apply_filters')) . '">' . rcube::Q($this->gettext('apply_filters')) . '</button>';
        $html .= '</form>';
        $html .= '</div>';

        if ($errors) {
            $html .= '<div class="ui-alert unified-inline-alert">' . rcube::Q(implode(' | ', $errors)) . '</div>';
        }

        $html .= '<div id="messagelist-content" class="scroller">';
        if (!$messages) {
            $html .= '<div class="unified-empty-list">' . rcube::Q($this->gettext('no_messages')) . '</div>';
        } else {
            // Dedicated list markup avoids Elastic's table.messagelist flex/line-height collisions.
            $html .= '<ul class="unified-messagelist" role="listbox" aria-label="' . rcube::Q($folder_title) . '">';
            foreach ($messages as $message) {
                $ts = (int) ($message['timestamp'] ?? 0);
                $date_short = $this->format_list_date($ts);
                $date_full = $ts > 0 ? date('Y-m-d H:i', $ts) : '';
                $sender_raw = trim((string) ($message['from'] ?? ''));
                $sender_short = $this->format_sender_name($sender_raw);
                $subject_text = trim((string) ($message['subject'] ?? '')) ?: '(no subject)';

                $is_selected = $selected_message
                    && $selected_message['account_key'] === $message['account_key']
                    && (int) $selected_message['uid'] === (int) $message['uid']
                    && $selected_message['folder'] === $message['folder'];

                $open_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                    . '&amp;_account=' . rawurlencode($message['account_key'])
                    . '&amp;_mbox=' . rawurlencode($message['folder'])
                    . '&amp;_uid=' . (int) $message['uid'] . $filter_qs;

                $pane_url = './?_task=mail&amp;_action=plugin.unified_inbox_pane&amp;_page=' . $page
                    . '&amp;_account=' . rawurlencode($message['account_key'])
                    . '&amp;_mbox=' . rawurlencode($message['folder'])
                    . '&amp;_uid=' . (int) $message['uid'] . $filter_qs;

                $item_classes = ['unified-msg-item'];
                if (empty($message['seen'])) {
                    $item_classes[] = 'is-unread';
                }
                if (!empty($message['flagged'])) {
                    $item_classes[] = 'is-flagged';
                }
                if ($is_selected) {
                    $item_classes[] = 'is-selected';
                }

                $html .= '<li class="' . implode(' ', $item_classes) . '" role="option" aria-selected="' . ($is_selected ? 'true' : 'false') . '">';
                $html .= '<a class="unified-msg-row" href="' . $open_url . '" data-pane-url="' . $pane_url . '"' . ($is_selected ? ' aria-current="true"' : '') . '>';
                $html .= '<div class="unified-msg-line unified-msg-top">';
                $html .= '<span class="unified-msg-sender" title="' . rcube::Q($sender_raw) . '">';
                if (empty($message['seen'])) {
                    $html .= '<span class="unified-unread-dot" aria-hidden="true"></span>';
                }
                $html .= '<span class="unified-msg-sender-text">' . rcube::Q($sender_short) . '</span>';
                $html .= '</span>';
                $html .= '<span class="unified-msg-date" title="' . rcube::Q($date_full) . '">' . rcube::Q($date_short) . '</span>';
                $html .= '</div>';

                $html .= '<div class="unified-msg-line unified-msg-mid">';
                $html .= '<span class="unified-msg-subject">' . rcube::Q($subject_text) . '</span>';
                if (!empty($message['flagged'])) {
                    $html .= '<span class="unified-msg-flag" aria-label="Flagged" title="Flagged">'
                        . '<svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round">'
                        . '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>'
                        . '</span>';
                }
                $html .= '</div>';

                $html .= '<div class="unified-msg-line unified-msg-origin">' . rcube::Q($message['account']) . '</div>';
                $html .= '</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';

        $html .= '<div class="footer unified-list-footer">';
        $html .= '<span class="unified-list-count">' . rcube::Q($folder_title) . ' · ' . $total_loaded . '</span>';
        $has_prev = $page > 1;
        $has_next = $total_loaded > $page * $per_page;
        if ($has_prev || $has_next) {
            $html .= '<span class="unified-list-pager">';
            if ($has_prev) {
                $html .= '<a class="unified-pager-btn" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page - 1) . $filter_qs . '">' . rcube::Q($this->gettext('previous')) . '</a>';
            }
            if ($has_next) {
                $html .= '<a class="unified-pager-btn" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . ($page + 1) . $filter_qs . '">' . rcube::Q($this->gettext('next')) . '</a>';
            }
            $html .= '</span>';
        }
        $html .= '</div></div>';

        // 3. Reading / Action / Reply Pane (#layout-content) matching Elastic's mail.html / message.html
        $content_selected = $selected_message ? ' selected' : '';
        $html .= '<div id="layout-content" class="unified-elastic-content' . $content_selected . '">';
        if (!$selected_message) {
            $html .= '<div class="header"><a class="button icon back-list-button" href="#back"><span class="inner">Back</span></a><span class="header-title">' . rcube::Q($folder_title) . '</span></div>';
            $html .= '<div class="content frame-content unified-reader-empty" role="main"><span class="hint">' . rcube::Q($this->gettext('select_message_hint')) . '</span></div>';
        } elseif ($is_reply_view) {
            $html .= $this->render_reply_pane($rc, $account_by_key[$selected_account_key], $selected_uid, $selected_mbox, $folder, $page, $reply_all, $filter_account, $search_query);
        } else {
            $html .= $this->render_message_pane($rc, $account_by_key[$selected_account_key], $selected_uid, $selected_mbox, $folder, $page, $filter_account, $filter_qs, $load_images);
        }
        $html .= '</div>';

        return $html;
    }

    private function render_message_pane(
        rcmail $rc,
        array $account,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        string $filter_account,
        string $filter_qs,
        bool $load_images
    ): string {
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            $message = $reader->fetch_message($uid, $mailbox, $load_images);
            $folders = $reader->list_folders();
            $token = rcube::Q($rc->get_request_token());

            $base_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
                . '&amp;_account=' . rawurlencode($account['key'])
                . '&amp;_mbox=' . rawurlencode($mailbox)
                . '&amp;_uid=' . $uid . $filter_qs;

            // Deliberately omit Elastic's .header class so Elastic ui.js/layout.less never reorders Move/Delete on full page loads.
            $html = '<div class="unified-reader-bar">';
            $html .= '<a class="unified-reader-back" href="./?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page . $filter_qs . '" title="Back">' . $this->toolbar_icon('back') . '<span>Back</span></a>';
            $html .= '<div class="unified-toolbar" role="group" aria-label="Message actions">';
            $html .= '<a class="unified-tb-btn is-primary" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account['key']) . '&amp;_mbox=' . rawurlencode($mailbox) . '&amp;_uid=' . $uid . $filter_qs . '" title="' . rcube::Q($this->gettext('reply')) . '">'
                . $this->toolbar_icon('reply') . '<span>' . rcube::Q($this->gettext('reply')) . '</span></a>';
            $html .= '<a class="unified-tb-btn" href="./?_task=mail&amp;_action=plugin.unified_inbox_reply&amp;_all=1&amp;_page=' . $page . '&amp;_account=' . rawurlencode($account['key']) . '&amp;_mbox=' . rawurlencode($mailbox) . '&amp;_uid=' . $uid . $filter_qs . '" title="' . rcube::Q($this->gettext('reply_all')) . '">'
                . $this->toolbar_icon('reply_all') . '<span>' . rcube::Q($this->gettext('reply_all')) . '</span></a>';

            $seen_op = !empty($message['seen']) ? 'mark_unread' : 'mark_read';
            $seen_label = !empty($message['seen']) ? $this->gettext('mark_unread') : $this->gettext('mark_read');
            $seen_icon = !empty($message['seen']) ? 'mail_unread' : 'mail_read';
            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, $seen_op, $seen_label, $seen_icon, 'is-seen-toggle');

            $is_flagged = !empty($message['flagged']);
            $flag_op = $is_flagged ? 'unflag' : 'flag';
            $flag_label = $is_flagged ? $this->gettext('unflag') : $this->gettext('flag');
            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, $flag_op, $flag_label, $is_flagged ? 'unflag' : 'flag', 'is-flag-toggle' . ($is_flagged ? ' is-flagged' : ''));

            if (count($folders) > 1) {
                $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_op" class="unified-inline-form unified-move-form">';
                $html .= '<input type="hidden" name="_token" value="' . $token . '">';
                $html .= '<input type="hidden" name="_account" value="' . rcube::Q($account['key']) . '">';
                $html .= '<input type="hidden" name="_uid" value="' . $uid . '">';
                $html .= '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">';
                $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
                $html .= '<input type="hidden" name="_page" value="' . $page . '">';
                $html .= '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">';
                $html .= '<input type="hidden" name="_op" value="move">';
                $html .= '<select name="_target_mbox" class="unified-move-select" aria-label="' . rcube::Q($this->gettext('move_to')) . '">';
                foreach ($folders as $target) {
                    if (strcasecmp($target, $mailbox) === 0) {
                        continue;
                    }
                    $html .= '<option value="' . rcube::Q($target) . '">' . rcube::Q($target) . '</option>';
                }
                $html .= '</select><button type="submit" class="unified-tb-btn" title="' . rcube::Q($this->gettext('move')) . '">'
                    . $this->toolbar_icon('move') . '<span>' . rcube::Q($this->gettext('move')) . '</span></button></form>';
            }

            $html .= $this->op_form($token, $account['key'], $uid, $mailbox, $folder, $page, $filter_account, 'delete', $this->gettext('delete'), 'delete', 'is-danger');
            $html .= '</div></div>';

            $html .= '<div class="content frame-content" role="main">';
            $html .= '<div class="unified-reader-header">';
            $html .= '<h2 class="unified-reader-subject">' . rcube::Q($message['subject'] ?: '(no subject)') . '</h2>';
            $html .= '<dl class="unified-reader-meta">';
            $html .= '<dt>' . rcube::Q($this->gettext('from')) . '</dt><dd>' . rcube::Q($message['from'] !== '' ? $message['from'] : '(unknown)') . '</dd>';
            if ($message['to'] !== '') {
                $html .= '<dt>To</dt><dd>' . rcube::Q($message['to']) . '</dd>';
            }
            if ($message['cc'] !== '') {
                $html .= '<dt>Cc</dt><dd>' . rcube::Q($message['cc']) . '</dd>';
            }
            if ($message['date'] !== '') {
                $html .= '<dt>' . rcube::Q($this->gettext('date')) . '</dt><dd class="unified-reader-date">' . rcube::Q($message['date']) . '</dd>';
            }
            $html .= '<dt>' . rcube::Q($this->gettext('account')) . '</dt><dd>' . rcube::Q($account['label']) . ' · ' . rcube::Q($mailbox) . '</dd>';
            $html .= '</dl></div>';

            $pane_base_url = './?_task=mail&amp;_action=plugin.unified_inbox_pane&amp;_page=' . $page
                . '&amp;_account=' . rawurlencode($account['key'])
                . '&amp;_mbox=' . rawurlencode($mailbox)
                . '&amp;_uid=' . $uid . $filter_qs;

            $html .= '<div class="unified-reader-content">';
            if (!empty($message['has_remote_images']) && !$load_images) {
                $html .= '<div class="unified-remote-notice">'
                    . '<span>Remote images are blocked to protect your privacy.</span>'
                    . '<a class="unified-load-images" href="' . $base_url . '&amp;_load_images=1" data-pane-url="' . $pane_base_url . '&amp;_load_images=1">' . rcube::Q($this->gettext('load_images')) . '</a>'
                    . '</div>';
            }
            if (!empty($message['attachments'])) {
                $html .= '<ul class="unified-attachments">';
                foreach ($message['attachments'] as $att) {
                    $size_kb = $att['size'] > 0 ? ' (' . max(1, (int) round($att['size'] / 1024)) . ' KB)' : '';
                    $html .= '<li class="unified-attachment"><span>' . rcube::Q($att['filename']) . rcube::Q($size_kb) . '</span></li>';
                }
                $html .= '</ul>';
            }
            $html .= '<div class="unified-message-body">' . $this->build_message_iframe((string) $message['body_html']) . '</div>';
            $html .= '</div></div>';
            return $html;
        } catch (Throwable $e) {
            rcube::raise_error([
                'code' => 500, 'type' => 'php', 'file' => __FILE__, 'line' => __LINE__,
                'message' => 'Unified Inbox message open failed: ' . $e->getMessage(),
            ], true, false);
            return '<div class="header"><span class="header-title">Error</span></div>'
                . '<div class="content frame-content"><div class="ui-alert">' . rcube::Q($this->gettext('message_unavailable')) . '</div></div>';
        }
    }

    private function render_reply_pane(
        rcmail $rc,
        array $account,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        bool $reply_all,
        string $filter_account = '',
        string $search_query = ''
    ): string {
        try {
            $reader = new UnifiedInboxImapReader($rc, $account);
            $ctx = $reader->fetch_reply_context($uid, $mailbox, $reply_all);
        } catch (Throwable $e) {
            return '<div class="unified-reader-bar"><span class="unified-reader-bar-title">Reply</span></div>'
                . '<div class="content frame-content"><div class="ui-alert">' . rcube::Q($e->getMessage()) . '</div></div>';
        }

        $filter_qs = '&amp;_folder=' . rawurlencode($folder)
            . ($filter_account !== '' ? '&amp;_filter_account=' . rawurlencode($filter_account) : '')
            . ($search_query !== '' ? '&amp;_q=' . rawurlencode($search_query) : '');

        $msg_page_url = './?_task=mail&amp;_action=plugin.unified_inbox&amp;_page=' . $page
            . '&amp;_account=' . rawurlencode($account['key'])
            . '&amp;_mbox=' . rawurlencode($mailbox)
            . '&amp;_uid=' . $uid . $filter_qs;

        $msg_pane_url = './?_task=mail&amp;_action=plugin.unified_inbox_pane&amp;_page=' . $page
            . '&amp;_account=' . rawurlencode($account['key'])
            . '&amp;_mbox=' . rawurlencode($mailbox)
            . '&amp;_uid=' . $uid . $filter_qs;

        $identities = (new UnifiedInboxAccountProvider($rc))->get_identities($account);
        $matched_identity = $this->match_reply_identity($identities, $ctx, $account);
        $from_display = $matched_identity
            ? $matched_identity['formatted']
            : ($account['identity_name'] !== '' ? $account['identity_name'] . ' <' . $account['email'] . '>' : $account['email']);

        $html = '<div class="unified-reader-bar">';
        $html .= '<div class="unified-toolbar" role="group" aria-label="Compose actions">';
        $html .= '<button type="submit" form="unified-compose-form" class="unified-tb-btn is-primary" title="' . rcube::Q($this->gettext('send_reply')) . '">'
            . $this->toolbar_icon('send') . '<span>' . rcube::Q($this->gettext('send_reply')) . '</span></button>';
        $html .= '<button type="button" id="unified-editor-toggle" class="unified-tb-btn" data-mode="plain" hidden="hidden" title="Switch editor format">'
            . $this->toolbar_icon('code') . '<span>Plain text</span></button>';
        $html .= '<a class="unified-tb-btn unified-cancel-reply" href="' . $msg_page_url . '" data-pane-url="' . $msg_pane_url . '" title="' . rcube::Q($this->gettext('cancel')) . '">'
            . $this->toolbar_icon('cancel') . '<span>' . rcube::Q($this->gettext('cancel')) . '</span></a>';
        $html .= '<span class="unified-compose-title">' . rcube::Q($reply_all ? $this->gettext('reply_all') : $this->gettext('reply')) . '</span>';
        $html .= '</div></div>';

        $html .= '<div class="content frame-content unified-compose-wrap" role="main">';
        $html .= '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_reply" id="unified-compose-form" class="unified-compose-form">';
        $html .= '<input type="hidden" name="_token" value="' . rcube::Q($rc->get_request_token()) . '">';
        $html .= '<input type="hidden" name="_account" value="' . rcube::Q($account['key']) . '">';
        $html .= '<input type="hidden" name="_uid" value="' . $uid . '">';
        $html .= '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">';
        $html .= '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">';
        $html .= '<input type="hidden" name="_page" value="' . $page . '">';
        $html .= '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">';
        $html .= '<input type="hidden" name="_q" value="' . rcube::Q($search_query) . '">';
        $html .= '<input type="hidden" name="_is_html" id="unified-compose-is-html" value="0">';
        $html .= '<input type="hidden" name="_in_reply_to" value="' . rcube::Q($ctx['in_reply_to']) . '">';
        $html .= '<input type="hidden" name="_references" value="' . rcube::Q($ctx['references']) . '">';

        $html .= '<div class="unified-compose-headers">';
        $html .= '<div class="unified-compose-row"><label for="unified-compose-from">' . rcube::Q($this->gettext('from')) . '</label>';
        if ($identities) {
            $selected_iid = $matched_identity ? (int) $matched_identity['identity_id'] : (int) $identities[0]['identity_id'];
            $html .= '<select id="unified-compose-from" name="_identity_id" title="' . rcube::Q($this->gettext('reply_identity_note')) . '">';
            foreach ($identities as $ident) {
                $sel = ((int) $ident['identity_id'] === $selected_iid && strcasecmp($ident['formatted'], $from_display) === 0)
                    ? ' selected="selected"'
                    : '';
                $html .= '<option value="' . (int) $ident['identity_id'] . '"' . $sel . '>' . rcube::Q($ident['formatted']) . '</option>';
            }
            $html .= '</select>';
        } else {
            $html .= '<input id="unified-compose-from" type="text" readonly="readonly" value="' . rcube::Q($from_display) . '" title="' . rcube::Q($this->gettext('reply_identity_note')) . '">';
        }
        $html .= '</div>';
        $html .= '<div class="unified-compose-row"><label for="unified-compose-to">To</label>'
            . '<input id="unified-compose-to" type="text" name="_to" required="required" value="' . rcube::Q($ctx['to']) . '"></div>';
        $html .= '<div class="unified-compose-row"><label for="unified-compose-cc">Cc</label>'
            . '<input id="unified-compose-cc" type="text" name="_cc" value="' . rcube::Q($ctx['cc']) . '"></div>';
        $html .= '<div class="unified-compose-row"><label for="unified-compose-subject">' . rcube::Q($this->gettext('subject')) . '</label>'
            . '<input id="unified-compose-subject" type="text" name="_subject" required="required" value="' . rcube::Q($ctx['subject']) . '"></div>';
        $html .= '</div>';

        $charset = defined('RCUBE_CHARSET') ? RCUBE_CHARSET : 'UTF-8';
        $html .= '<div class="unified-compose-editor">';
        $html .= '<textarea id="unified-compose-body" name="_body" rows="16" spellcheck="true">' . htmlspecialchars((string) $ctx['quoted_body'], ENT_QUOTES | ENT_SUBSTITUTE, $charset) . '</textarea>';
        $html .= '<textarea id="unified-compose-plain-seed" style="display:none" aria-hidden="true">' . htmlspecialchars((string) $ctx['quoted_body'], ENT_QUOTES | ENT_SUBSTITUTE, $charset) . '</textarea>';
        $html .= '<textarea id="unified-compose-html-seed" style="display:none" aria-hidden="true">' . htmlspecialchars((string) $ctx['quoted_html'], ENT_QUOTES | ENT_SUBSTITUTE, $charset) . '</textarea>';
        $html .= '</div>';

        $html .= '<div class="unified-compose-footer">';
        $html .= '<span class="unified-compose-hint">' . rcube::Q($this->gettext('reply_identity_note')) . ' <strong id="unified-compose-from-label">' . rcube::Q($from_display) . '</strong></span>';
        $html .= '</div></form></div>';

        return $html;
    }

    /** Pick the Roundcube identity matching the address the original message was sent to. */
    private function match_reply_identity(array $identities, array $ctx, array $fallback_account): ?array
    {
        if (!$identities) {
            return null;
        }

        $header_priority = [
            (string) ($ctx['to_header'] ?? ''),
            (string) ($ctx['cc_header'] ?? ''),
            (string) ($ctx['delivered_to'] ?? ''),
            (string) ($ctx['x_original_to'] ?? ''),
            (string) ($ctx['envelope_to'] ?? ''),
        ];

        foreach ($header_priority as $raw_hdr) {
            if ($raw_hdr === '') {
                continue;
            }
            if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $raw_hdr, $matches)) {
                foreach ($matches[0] as $addr) {
                    $needle = strtolower(trim($addr));
                    foreach ($identities as $ident) {
                        if (strtolower($ident['email']) === $needle) {
                            return $ident;
                        }
                    }
                }
            }
        }

        $acc_iid = (int) ($fallback_account['iid'] ?? 0);
        if ($acc_iid > 0) {
            foreach ($identities as $ident) {
                if ((int) $ident['identity_id'] === $acc_iid) {
                    return $ident;
                }
            }
        }

        $acc_email = strtolower(trim((string) ($fallback_account['email'] ?? '')));
        if ($acc_email !== '') {
            foreach ($identities as $ident) {
                if (strtolower($ident['email']) === $acc_email) {
                    return $ident;
                }
            }
        }

        return $identities[0];
    }

    private function op_form(
        string $token,
        string $account_key,
        int $uid,
        string $mailbox,
        string $folder,
        int $page,
        string $filter_account,
        string $op,
        string $label,
        string $icon_name = '',
        string $extra_class = ''
    ): string {
        $btn_class = 'unified-tb-btn' . ($extra_class !== '' ? ' ' . $extra_class : '');
        $icon = $icon_name !== '' ? $this->toolbar_icon($icon_name) : '';
        return '<form method="post" action="./?_task=mail&amp;_action=plugin.unified_inbox_op" class="unified-inline-form">'
            . '<input type="hidden" name="_token" value="' . $token . '">'
            . '<input type="hidden" name="_account" value="' . rcube::Q($account_key) . '">'
            . '<input type="hidden" name="_uid" value="' . $uid . '">'
            . '<input type="hidden" name="_mbox" value="' . rcube::Q($mailbox) . '">'
            . '<input type="hidden" name="_folder" value="' . rcube::Q($folder) . '">'
            . '<input type="hidden" name="_page" value="' . $page . '">'
            . '<input type="hidden" name="_filter_account" value="' . rcube::Q($filter_account) . '">'
            . '<input type="hidden" name="_op" value="' . rcube::Q($op) . '">'
            . '<button type="submit" class="' . $btn_class . '" title="' . rcube::Q($label) . '"'
            . ($op === 'delete' ? ' data-confirm="' . rcube::Q($this->gettext('confirm_delete')) . '"' : '')
            . '>' . $icon . '<span>' . rcube::Q($label) . '</span></button></form>';
    }

    private function toolbar_icon(string $name): string
    {
        $base = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">';
        switch ($name) {
            case 'reply':
                return $base . '<polyline points="9 17 4 12 9 7"></polyline><path d="M20 18v-2a4 4 0 0 0-4-4H4"></path></svg>';
            case 'reply_all':
                return $base . '<polyline points="7 17 2 12 7 7"></polyline><polyline points="12 17 7 12 12 7"></polyline><path d="M22 18v-2a4 4 0 0 0-4-4H7"></path></svg>';
            case 'mail_read':
                return $base . '<path d="M21.2 8.4c.5.38.8.97.8 1.6v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V10a2 2 0 0 1 .8-1.6l8-6a2 2 0 0 1 2.4 0l8 6Z"></path><path d="m22 10-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 10"></path></svg>';
            case 'mail_unread':
                return $base . '<rect width="20" height="16" x="2" y="4" rx="2"></rect><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"></path></svg>';
            case 'flag':
                return $base . '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>';
            case 'unflag':
                return '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>';
            case 'move':
                return $base . '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"></path><path d="M12 10v6"></path><path d="m15 13-3 3-3-3"></path></svg>';
            case 'delete':
                return $base . '<path d="M3 6h18"></path><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"></path><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"></path></svg>';
            case 'send':
                return $base . '<line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>';
            case 'cancel':
                return $base . '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';
            case 'code':
                return $base . '<polyline points="16 18 22 12 16 6"></polyline><polyline points="8 6 2 12 8 18"></polyline></svg>';
            case 'back':
                return $base . '<polyline points="15 18 9 12 15 6"></polyline></svg>';
            default:
                return '';
        }
    }
    /** Show a compact display name for list rows while keeping the full RFC address in title="". */
    private function format_sender_name(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '(unknown)';
        }
        if (preg_match('/^(.+?)\s*<[^>]+>$/', $raw, $m)) {
            $name = trim($m[1], " \t\"'");
            if ($name !== '') {
                return $name;
            }
        }
        if (preg_match('/^<([^<>]+)>$/', $raw, $m)) {
            return trim($m[1]);
        }
        return trim($raw, " \t\"'");
    }

    /** Roundcube-style compact timestamp: HH:MM today, "M j" this year, YYYY-MM-DD otherwise. */
    private function format_list_date(int $timestamp): string
    {
        if ($timestamp <= 0) {
            return '';
        }
        if (date('Y-m-d', $timestamp) === date('Y-m-d')) {
            return date('H:i', $timestamp);
        }
        if (date('Y', $timestamp) === date('Y')) {
            return date('M j', $timestamp);
        }
        return date('Y-m-d', $timestamp);
    }
    /** Wrap sanitized email HTML in a sandboxed iframe so no message CSS/font/width can affect Roundcube's shell. */
    private function build_message_iframe(string $body_html): string
    {
        $is_plain = strpos($body_html, 'unified-message-plain') !== false;
        $body_class = $is_plain ? 'is-plain' : 'is-html';
        $srcdoc = '<!doctype html><html><head><meta charset="utf-8">'
            . '<meta name="referrer" content="no-referrer">'
            . '<base target="_blank">'
            . '<style>'
            . 'html,body{margin:0;padding:0;height:auto!important;min-height:0!important;background:#fff;color:#1f2937;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.48;overflow-x:auto;}'
            . 'body{padding:2px 2px 10px;}'
            . 'body.is-plain.is-dark{background:#21292c;color:#e5ecee;}'
            . 'body.is-plain.is-dark a{color:#37beff;}'
            . 'img{height:auto;vertical-align:middle;}'
            . '.unified-message-html > img{max-width:100%;}'
            . 'pre,code{white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:12.5px;}'
            . 'blockquote{margin:.45em 0;padding-left:.85em;border-left:2px solid #cbd5e1;color:#475569;}'
            . 'body.is-plain.is-dark blockquote{border-left-color:#475569;color:#94a3b8;}'
            . 'p{margin-block:.35em;}'
            . 'p:empty{display:none;}'
            . 'a{color:#1769aa;}'
            . '.unified-message-html{max-width:100%;overflow-x:auto;}'
            . '.unified-message-plain{word-break:break-word;overflow-wrap:anywhere;}'
            . '.hint{color:#64748b;}'
            . '</style></head><body class="' . $body_class . '">' . $body_html . '</body></html>';

        return '<iframe class="unified-message-frame" title="Message content" '
            . 'sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" '
            . 'referrerpolicy="no-referrer" '
            . 'srcdoc="' . htmlspecialchars($srcdoc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></iframe>';
    }
}
