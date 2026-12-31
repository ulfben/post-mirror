<?php

/**
 * WP_List_Table lists for queue problems, seen posts, reconcile and report.
 * Loaded on demand so front-end requests never need the admin list classes.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and shows fresh state on these administrator pages.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column names come from $wpdb->prefix and fixed whitelists; all values are prepared.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Query fragments come from fixed whitelists and prepared values; PHPCS cannot see inside them.

if (!class_exists('Pmir_List_Table')) {
    abstract class Pmir_List_Table extends WP_List_Table
    {
        protected int $per_page = 20;

        public function __construct(mixed $args = [])
        {
            parent::__construct($args);
        }

        public function pmir_plural(): string
        {
            return (string) $this->_args['plural'];
        }

        /**
         * Read paging, sorting and search inputs shared by these lists.
         *
         * @return array{0: int, 1: string, 2: string, 3: string}
         */
        protected function paging_args(): array
        {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list controls; no action is taken here.
            $paged = isset($_REQUEST['paged']) ? max(1, absint($_REQUEST['paged'])) : 1;
            $order = isset($_REQUEST['order']) && strtolower(sanitize_key(wp_unslash($_REQUEST['order']))) === 'desc' ? 'DESC' : 'ASC';
            $orderby = isset($_REQUEST['orderby']) ? sanitize_key(wp_unslash($_REQUEST['orderby'])) : '';
            $search = isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            return [$paged, $orderby, $order, $search];
        }

        protected function item_urn(mixed $item): string
        {
            if (is_object($item)) {
                return (string) ($item->urn ?? '');
            }
            return (string) ($item['urn'] ?? '');
        }

        protected function checkbox(mixed $item): string
        {
            return sprintf(
                '<input type="checkbox" name="urn[]" value="%s" />',
                esc_attr($this->item_urn($item)),
            );
        }

        protected function like_placeholder(string $search): string
        {
            global $wpdb;
            return '%' . $wpdb->esc_like($search) . '%';
        }

        protected function pagination_args(int $total): void
        {
            $this->set_pagination_args([
                'total_items' => (int) $total,
                'per_page' => $this->per_page,
                'total_pages' => (int) ceil($total / $this->per_page),
            ]);
        }

        /** Cache this table's columns without relying on the screen's column cache. */
        protected function set_column_headers(): void
        {
            $columns = $this->get_columns();
            $hidden = get_hidden_columns($this->screen);
            $this->_column_headers = [
                $columns,
                $hidden,
                $this->get_sortable_columns(),
                $this->get_default_primary_column_name(),
            ];
        }

        protected function view_link(string $page, string $key, string $label, int $count, string $current): string
        {
            $url = pmir_admin_page_url($page, ['view' => $key]);
            return sprintf(
                '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
                esc_url($url),
                $key === $current ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                esc_html((string) (int) $count),
            );
        }

        /**
         * @return array<string, string>
         */
        protected function lists_views(string $current): array
        {
            $counts = pmir_list_view_counts();
            return [
                'problems' => $this->view_link(
                    'post-mirror-lists',
                    'problems',
                    __('Failed and blocked', 'post-mirror'),
                    $counts['problems'],
                    $current,
                ),
                'skipped' => $this->view_link(
                    'post-mirror-lists',
                    'skipped',
                    __('Skipped', 'post-mirror'),
                    $counts['skipped'],
                    $current,
                ),
                'rejected' => $this->view_link(
                    'post-mirror-lists',
                    'rejected',
                    __('Rejected', 'post-mirror'),
                    $counts['rejected'],
                    $current,
                ),
                'requests' => $this->view_link(
                    'post-mirror-lists',
                    'requests',
                    __('Requested', 'post-mirror'),
                    $counts['requests'],
                    $current,
                ),
            ];
        }

        /**
         * @return array<string, string>
         */
        protected function report_views(string $current): array
        {
            $counts = pmir_report_view_counts();
            return [
                'reasons_rejected' => $this->view_link(
                    'post-mirror-report',
                    'reasons_rejected',
                    __('Rejected reasons', 'post-mirror'),
                    $counts['reasons_rejected'],
                    $current,
                ),
                'reasons_skipped' => $this->view_link(
                    'post-mirror-report',
                    'reasons_skipped',
                    __('Skipped reasons', 'post-mirror'),
                    $counts['reasons_skipped'],
                    $current,
                ),
                'skipped_reshares' => $this->view_link(
                    'post-mirror-report',
                    'skipped_reshares',
                    __('Skipped reshares', 'post-mirror'),
                    $counts['skipped_reshares'],
                    $current,
                ),
            ];
        }
    }
}

/** Failed and blocked jobs on the jobs table. */
class Pmir_Problems_Table extends Pmir_List_Table
{
    public function __construct()
    {
        parent::__construct([
            'singular' => 'post',
            'plural' => 'post-mirror-problems',
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'urn' => esc_html__('Post', 'post-mirror'),
            'state' => esc_html__('State', 'post-mirror'),
            'attempts' => esc_html__('Attempts', 'post-mirror'),
            'error' => esc_html__('Reason', 'post-mirror'),
        ];
    }

    public function get_sortable_columns(): array
    {
        return [
            'urn' => ['urn', false],
            'state' => ['state', false],
            'attempts' => ['attempts', false],
        ];
    }

    public function get_bulk_actions(): array
    {
        return ['retry' => esc_html__('Retry selected', 'post-mirror')];
    }

    protected function get_views(): array
    {
        return $this->lists_views('problems');
    }

    public function prepare_items(): void
    {
        global $wpdb;
        [$paged, $orderby, $order, $search] = $this->paging_args();
        $columns = ['urn' => 'urn', 'state' => 'state', 'attempts' => 'attempts'];
        $sort = esc_sql($columns[$orderby] ?? 'urn');
        $direction = esc_sql($order === 'DESC' ? 'DESC' : 'ASC');
        $like = $this->like_placeholder($search);
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('failed', 'blocked') AND (urn LIKE %s OR error LIKE %s)",
            $like,
            $like,
        ));
        $offset = ($paged - 1) * $this->per_page;
        $this->items = $wpdb->get_results($wpdb->prepare(
            "SELECT urn, state, attempts, error FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('failed', 'blocked') AND (urn LIKE %s OR error LIKE %s) ORDER BY $sort $direction, urn ASC LIMIT %d OFFSET %d",
            $like,
            $like,
            $this->per_page,
            $offset,
        ));
        $this->pagination_args($total);
        $this->set_column_headers();
    }

    public function no_items(): void
    {
        esc_html_e('No failed or blocked posts.', 'post-mirror');
    }

    /** @param mixed $item */
    public function column_cb(mixed $item): string
    {
        return $this->checkbox($item);
    }

    public function column_urn(mixed $item): string
    {
        $actions = [
            'retry' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(pmir_retry_link((string) $item->urn)),
                esc_html__('Retry', 'post-mirror'),
            ),
        ];
        return '<code>' . esc_html((string) $item->urn) . '</code>' . $this->row_actions($actions);
    }

    public function column_state(mixed $item): string
    {
        return esc_html((string) $item->state);
    }

    public function column_attempts(mixed $item): string
    {
        return esc_html((string) (int) $item->attempts);
    }

    public function column_error(mixed $item): string
    {
        return esc_html((string) $item->error);
    }

}

/** Skipped or rejected posts in seen_posts that have no job row. */
class Pmir_Seen_Table extends Pmir_List_Table
{
    private string $outcome;
    /** @var list<string>|null */
    private ?array $reasons;

    public function __construct(mixed $outcome, mixed $reasons = null)
    {
        $this->outcome = (string) $outcome;
        $this->reasons = is_array($reasons) ? array_values(array_map('strval', $reasons)) : null;
        parent::__construct([
            'singular' => 'post',
            'plural' => 'post-mirror-' . $this->outcome,
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'urn' => esc_html__('Post', 'post-mirror'),
            'reason' => esc_html__('Reason', 'post-mirror'),
            'first_seen' => esc_html__('First seen', 'post-mirror'),
            'last_seen' => esc_html__('Last seen', 'post-mirror'),
            'seen' => esc_html__('Seen', 'post-mirror'),
        ];
    }

    public function get_sortable_columns(): array
    {
        return [
            'urn' => ['urn', false],
            'reason' => ['reason', false],
            'first_seen' => ['first_seen', false],
            'last_seen' => ['last_seen', true],
            'seen' => ['seen', true],
        ];
    }

    public function get_bulk_actions(): array
    {
        return ['fetch' => esc_html__('Fetch selected', 'post-mirror')];
    }

    protected function get_views(): array
    {
        if ($this->reasons !== null) {
            return $this->report_views('skipped_reshares');
        }
        return $this->lists_views($this->outcome);
    }

    public function prepare_items(): void
    {
        global $wpdb;
        [$paged, $orderby, $order, $search] = $this->paging_args();
        $columns = [
            'urn' => 's.urn',
            'reason' => 's.reason',
            'first_seen' => 's.first_seen',
            'last_seen' => 's.last_seen',
            'seen' => 's.seen',
        ];
        $sort = esc_sql($columns[$orderby] ?? 's.last_seen');
        $direction = esc_sql($orderby === '' ? 'DESC' : ($order === 'DESC' ? 'DESC' : 'ASC'));
        $reason_in = implode(', ', array_fill(0, count((array) $this->reasons), '%s'));
        $reason_sql = $reason_in === '' ? '' : " AND s.reason IN ($reason_in)";
        $where = "s.outcome = %s AND (s.urn LIKE %s OR s.reason LIKE %s)$reason_sql"
            . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)";
        $like = $this->like_placeholder($search);
        $params = [$this->outcome, $like, $like];
        if (is_array($this->reasons)) {
            $params = array_merge($params, $this->reasons);
        }
        $count_sql = "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_seen_posts s WHERE $where";
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, ...$params));
        $offset = ($paged - 1) * $this->per_page;
        $query = "SELECT s.urn, s.reason, s.first_seen, s.last_seen, s.seen FROM {$wpdb->prefix}pmir_seen_posts s WHERE $where"
            . " ORDER BY $sort $direction, s.urn ASC LIMIT %d OFFSET %d";
        $this->items = $wpdb->get_results($wpdb->prepare($query, ...[...$params, $this->per_page, $offset]));
        $this->pagination_args($total);
        $this->set_column_headers();
    }

    public function no_items(): void
    {
        if ($this->outcome === 'rejected') {
            esc_html_e('No rejected posts.', 'post-mirror');
        } elseif ($this->reasons !== null) {
            esc_html_e('No skipped reshares.', 'post-mirror');
        } else {
            esc_html_e('No skipped posts.', 'post-mirror');
        }
    }

    /** @param mixed $item */
    public function column_cb(mixed $item): string
    {
        return $this->checkbox($item);
    }

    public function column_urn(mixed $item): string
    {
        $urn = (string) $item->urn;
        $action = sprintf(
            '<a href="%s">%s</a>',
            esc_url(pmir_fetch_link($urn)),
            esc_html__('Fetch', 'post-mirror'),
        );
        if ($this->outcome === 'skipped') {
            return sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url('https://www.linkedin.com/feed/update/' . $urn . '/'),
                esc_html($urn),
            ) . $this->row_actions(['fetch' => $action]);
        }
        return '<code>' . esc_html($urn) . '</code>' . $this->row_actions(['fetch' => $action]);
    }

    public function column_reason(mixed $item): string
    {
        return esc_html((string) $item->reason);
    }

    public function column_first_seen(mixed $item): string
    {
        return esc_html(pmir_admin_time((string) $item->first_seen));
    }

    public function column_last_seen(mixed $item): string
    {
        return esc_html(pmir_admin_time((string) $item->last_seen));
    }

    public function column_seen(mixed $item): string
    {
        return esc_html((string) (int) $item->seen);
    }

}

/** Open requests for posts to fetch from LinkedIn. */
class Pmir_Requests_Table extends Pmir_List_Table
{
    public function __construct()
    {
        parent::__construct([
            'singular' => 'request',
            'plural' => 'post-mirror-requests',
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'urn' => esc_html__('Post', 'post-mirror'),
            'requested_by' => esc_html__('Requested by', 'post-mirror'),
            'requested_at' => esc_html__('Requested', 'post-mirror'),
        ];
    }

    public function get_sortable_columns(): array
    {
        return [
            'urn' => ['urn', false],
            'requested_by' => ['requested_by', false],
            'requested_at' => ['requested_at', true],
        ];
    }

    public function get_bulk_actions(): array
    {
        return ['fetch' => esc_html__('Fetch selected', 'post-mirror')];
    }

    protected function get_views(): array
    {
        return $this->lists_views('requests');
    }

    public function prepare_items(): void
    {
        global $wpdb;
        [$paged, $orderby, $order, $search] = $this->paging_args();
        $columns = [
            'urn' => 'urn',
            'requested_by' => 'requested_by',
            'requested_at' => 'requested_at',
        ];
        $sort = esc_sql($columns[$orderby] ?? 'requested_at');
        $direction = esc_sql($orderby === '' ? 'ASC' : ($order === 'DESC' ? 'DESC' : 'ASC'));
        $like = $this->like_placeholder($search);
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_requests WHERE urn LIKE %s OR requested_by LIKE %s",
            $like,
            $like,
        ));
        $offset = ($paged - 1) * $this->per_page;
        $this->items = $wpdb->get_results($wpdb->prepare(
            "SELECT urn, requested_by, requested_at FROM {$wpdb->prefix}pmir_requests
             WHERE urn LIKE %s OR requested_by LIKE %s ORDER BY $sort $direction, urn ASC LIMIT %d OFFSET %d",
            $like,
            $like,
            $this->per_page,
            $offset,
        ));
        $this->pagination_args($total);
        $this->set_column_headers();
    }

    public function no_items(): void
    {
        esc_html_e('No open requests.', 'post-mirror');
    }

    /** @param mixed $item */
    public function column_cb(mixed $item): string
    {
        return $this->checkbox($item);
    }

    public function column_urn(mixed $item): string
    {
        $urn = (string) $item->urn;
        $actions = [
            'fetch' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(pmir_fetch_link($urn)),
                esc_html__('Fetch', 'post-mirror'),
            ),
        ];
        return '<code>' . esc_html($urn) . '</code>' . $this->row_actions($actions);
    }

    public function column_requested_by(mixed $item): string
    {
        $source = (string) $item->requested_by;
        if ($source === 'automatic') {
            return esc_html__('Automatic', 'post-mirror');
        }
        if ($source === 'person') {
            return esc_html__('Person', 'post-mirror');
        }
        return esc_html($source);
    }

    public function column_requested_at(mixed $item): string
    {
        return esc_html(pmir_admin_time((string) $item->requested_at));
    }
}

/** One of the four reconcile differences, built from pmir_reconcile(). */
class Pmir_Reconcile_Table extends Pmir_List_Table
{
    private string $kind;
    /** @var list<array<string, mixed>> */
    private array $rows;
    /** @var array<string, int> */
    private array $counts;

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, int>|null $counts
     */
    public function __construct(mixed $kind, array $rows, ?array $counts = null)
    {
        $this->kind = (string) $kind;
        $this->rows = $rows;
        $this->counts = $counts ?? [$this->kind => count($this->rows)];
        parent::__construct([
            'singular' => 'post',
            'plural' => 'post-mirror-reconcile-' . $this->kind,
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        $columns = [
            'cb' => '<input type="checkbox" />',
            'urn' => esc_html__('Post', 'post-mirror'),
            'wp_id' => esc_html__('WordPress ID', 'post-mirror'),
        ];
        if ($this->kind === 'reassigned') {
            $columns['wordpress_source'] = esc_html__('WordPress source now', 'post-mirror');
        }
        return $columns;
    }

    public function get_sortable_columns(): array
    {
        $columns = ['urn' => ['urn', false], 'wp_id' => ['wp_id', false]];
        if ($this->kind === 'reassigned') {
            $columns['wordpress_source'] = ['wordpress_source', false];
        }
        return $columns;
    }

    public function get_bulk_actions(): array
    {
        return ['fetch' => esc_html__('Fetch selected', 'post-mirror')];
    }

    protected function get_views(): array
    {
        $labels = [
            'missing' => __('Missing from WordPress', 'post-mirror'),
            'in_trash' => __('In the WordPress trash', 'post-mirror'),
            'reassigned' => __('WordPress ID now belongs to another source', 'post-mirror'),
            'unknown_imports' => __('Finished imports the queue does not know', 'post-mirror'),
        ];
        $views = [];
        foreach ($labels as $key => $label) {
            $views[$key] = $this->view_link(
                'post-mirror-reconcile',
                $key,
                $label,
                $this->counts[$key] ?? 0,
                $this->kind,
            );
        }
        return $views;
    }

    public function prepare_items(): void
    {
        [$paged, $orderby, $order, $search] = $this->paging_args();
        $rows = $this->rows;
        if ($search !== '') {
            $rows = array_values(array_filter($rows, static function (array $row) use ($search): bool {
                foreach (['urn', 'wp_id', 'wordpress_source'] as $field) {
                    if (stripos((string) ($row[$field] ?? ''), $search) !== false) {
                        return true;
                    }
                }
                return false;
            }));
        }
        $sortable = ['urn', 'wp_id', 'wordpress_source'];
        if (in_array($orderby, $sortable, true)) {
            usort($rows, static function (array $left, array $right) use ($orderby, $order): int {
                $a = $left[$orderby] ?? '';
                $b = $right[$orderby] ?? '';
                if ($a === $b) {
                    return strcmp((string) ($left['urn'] ?? ''), (string) ($right['urn'] ?? ''));
                }
                $result = $a <=> $b;
                return $order === 'DESC' ? -$result : $result;
            });
        }
        $total = count($rows);
        $offset = ($paged - 1) * $this->per_page;
        $this->items = array_slice($rows, $offset, $this->per_page);
        $this->pagination_args($total);
        $this->set_column_headers();
    }

    public function no_items(): void
    {
        esc_html_e('Nothing found.', 'post-mirror');
    }

    /** @param mixed $item */
    public function column_cb(mixed $item): string
    {
        return $this->checkbox($item);
    }

    public function column_urn(mixed $item): string
    {
        $actions = [
            'fetch' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(pmir_fetch_link((string) ($item['urn'] ?? ''))),
                esc_html__('Fetch', 'post-mirror'),
            ),
        ];
        return '<code>' . esc_html((string) ($item['urn'] ?? '')) . '</code>' . $this->row_actions($actions);
    }

    public function column_wp_id(mixed $item): string
    {
        if (!isset($item['wp_id'])) {
            return esc_html__('No WordPress ID', 'post-mirror');
        }
        return esc_html((string) (int) $item['wp_id']);
    }

    public function column_wordpress_source(mixed $item): string
    {
        return '<code>' . esc_html((string) ($item['wordpress_source'] ?? '')) . '</code>';
    }

}

/** Grouped skipped or rejected reasons for the report page. */
class Pmir_Reasons_Table extends Pmir_List_Table
{
    private string $outcome;

    public function __construct(mixed $outcome)
    {
        $this->outcome = (string) $outcome;
        parent::__construct([
            'singular' => 'reason',
            'plural' => 'post-mirror-reasons-' . $this->outcome,
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        return [
            'reason' => esc_html__('Reason', 'post-mirror'),
            'count' => esc_html__('Count', 'post-mirror'),
        ];
    }

    public function get_sortable_columns(): array
    {
        return [
            'reason' => ['reason', false],
            'count' => ['count', true],
        ];
    }

    public function get_bulk_actions(): array
    {
        return [];
    }

    protected function get_views(): array
    {
        return $this->report_views('reasons_' . $this->outcome);
    }

    public function prepare_items(): void
    {
        global $wpdb;
        [$paged, $orderby, $order, $search] = $this->paging_args();
        $sort = esc_sql($orderby === 'reason' ? 'reason' : 'count');
        $direction = esc_sql($orderby === 'reason' ? ($order === 'DESC' ? 'DESC' : 'ASC') : 'DESC');
        $where = "s.outcome = %s AND s.reason LIKE %s"
            . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)";
        $params = [$this->outcome, $this->like_placeholder($search)];
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (SELECT 1 FROM {$wpdb->prefix}pmir_seen_posts s WHERE $where GROUP BY s.reason) AS grouped",
            ...$params,
        ));
        $offset = ($paged - 1) * $this->per_page;
        $query = "SELECT s.reason, COUNT(*) AS count FROM {$wpdb->prefix}pmir_seen_posts s WHERE $where"
            . " GROUP BY s.reason ORDER BY $sort $direction, s.reason ASC LIMIT %d OFFSET %d";
        $this->items = $wpdb->get_results($wpdb->prepare($query, ...[...$params, $this->per_page, $offset]));
        $this->pagination_args($total);
        $this->set_column_headers();
    }

    public function no_items(): void
    {
        if ($this->outcome === 'rejected') {
            esc_html_e('No rejected reasons recorded.', 'post-mirror');
        } else {
            esc_html_e('No skipped reasons recorded.', 'post-mirror');
        }
    }

    public function column_reason(mixed $item): string
    {
        return esc_html((string) $item->reason);
    }

    public function column_count(mixed $item): string
    {
        return esc_html((string) (int) $item->count);
    }
}

/**
 * Counts for the failed/blocked, skipped, rejected and requested list views.
 *
 * @return array{problems: int, skipped: int, rejected: int, requests: int}
 */
function pmir_list_view_counts(): array
{
    global $wpdb;
    return [
        'problems' => (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('failed', 'blocked')",
        ),
        'skipped' => (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_seen_posts s WHERE s.outcome = 'skipped'
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)",
        ),
        'rejected' => (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_seen_posts s WHERE s.outcome = 'rejected'
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)",
        ),
        'requests' => (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_requests",
        ),
    ];
}

/**
 * Counts for the report page's three views.
 *
 * @return array{reasons_rejected: int, reasons_skipped: int, skipped_reshares: int}
 */
function pmir_report_view_counts(): array
{
    global $wpdb;
    $reason_count = static function (string $outcome) use ($wpdb): int {
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (SELECT 1 FROM {$wpdb->prefix}pmir_seen_posts s
             WHERE s.outcome = %s
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)
             GROUP BY s.reason) AS grouped",
            $outcome,
        ));
    };
    return [
        'reasons_rejected' => $reason_count('rejected'),
        'reasons_skipped' => $reason_count('skipped'),
        'skipped_reshares' => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_seen_posts s
             WHERE s.outcome = 'skipped' AND s.reason IN (%s, %s)
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}pmir_jobs j WHERE j.urn = s.urn)",
            PMIR_SHORT_RESHARE_REASON,
            PMIR_LEGACY_RESHARE_REASON,
        )),
    ];
}

/** Return the list table for a bulk action identifier, or null. */
function pmir_list_table_for(mixed $which): ?Pmir_List_Table
{
    pmir_require_list_tables();
    switch ((string) $which) {
        case 'problems':
            return new Pmir_Problems_Table();
        case 'skipped':
            return new Pmir_Seen_Table('skipped');
        case 'rejected':
            return new Pmir_Seen_Table('rejected');
        case 'requests':
            return new Pmir_Requests_Table();
        case 'reasons_rejected':
            return new Pmir_Reasons_Table('rejected');
        case 'reasons_skipped':
            return new Pmir_Reasons_Table('skipped');
        case 'reconcile_missing':
        case 'reconcile_in_trash':
        case 'reconcile_reassigned':
        case 'reconcile_unknown_imports':
            return new Pmir_Reconcile_Table(substr((string) $which, strlen('reconcile_')), []);
    }
    return null;
}
