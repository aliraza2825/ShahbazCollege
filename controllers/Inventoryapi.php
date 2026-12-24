<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Inventory JSON API for React POS shell
 * Base: /index.php/inventoryapi/{method}
 * Auth: same X-Pos-Token as Posapi; requires access.inventory (or Admin)
 */
class Inventoryapi extends CI_Controller {

	private $current_user = null;
	private $access_row = null;
	private $inventory_campus_ids = null;
	private $pr_campus_ids = null;

	public function __construct()
	{
		parent::__construct();
		$this->_cors();
		if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
			http_response_code(204);
			exit;
		}
		$this->current_user = $this->_auth_user();
		if (!$this->current_user) {
			$this->_json(array('success' => false, 'message' => 'Unauthorized'), 401);
		}
		// Prefetch access/campuses with raw SQL so query-builder state stays clean
		$this->_access();
		$this->_inventory_campus_ids();
		$this->_pr_campus_ids();
		if (!$this->_can_use_inventory_api()) {
			$this->_json(array('success' => false, 'message' => 'No inventory access'), 403);
		}
	}

	private function _cors()
	{
		$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '*';
		$allowed = array(
			'http://localhost:5173', 'http://localhost:4173', 'http://127.0.0.1:5173',
			'https://pos.shahbazcollegeofpharmacy.edu.pk', 'http://pos.shahbazcollegeofpharmacy.edu.pk',
		);
		if ($origin === '*' || in_array($origin, $allowed)) {
			header('Access-Control-Allow-Origin: ' . ($origin === '*' ? '*' : $origin));
		} elseif (preg_match('/^https?:\\/\\/(localhost|127\\.0\\.0\\.1)(:\\d+)?$/', $origin)) {
			header('Access-Control-Allow-Origin: ' . $origin);
		}
		header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
		header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Pos-Token');
		header('Access-Control-Allow-Credentials: true');
	}

	private function _json($data, $code = 200)
	{
		http_response_code($code);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode($data);
		exit;
	}

	private function _body()
	{
		$raw = file_get_contents('php://input');
		$json = json_decode($raw, true);
		if (is_array($json) && count($json)) return $json;
		return $this->input->post() ? $this->input->post() : array();
	}

	/** Display name for audit trails (approve / payment / gate / GRN). */
	private function _actor_name()
	{
		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		return $name !== '' ? $name : 'POS';
	}

	private function _bank_debit($row)
	{
		if (!$row) return 0.0;
		$value = isset($row['debit']) ? $row['debit'] : 0;
		return (float)str_replace(',', '', (string)$value);
	}

	/** Extend product_history with destination + batch for move audit. */
	private function _ensure_product_history_move_columns()
	{
		if (!$this->db->table_exists('product_history')) return;
		$cols = array(
			'to_campus_id' => "ALTER TABLE `product_history` ADD `to_campus_id` INT(11) NULL DEFAULT NULL",
			'to_room_id' => "ALTER TABLE `product_history` ADD `to_room_id` INT(11) NULL DEFAULT NULL",
			'to_subroom_id' => "ALTER TABLE `product_history` ADD `to_subroom_id` INT(11) NULL DEFAULT NULL",
			'move_batch_id' => "ALTER TABLE `product_history` ADD `move_batch_id` VARCHAR(64) NULL DEFAULT NULL",
		);
		foreach ($cols as $col => $sql) {
			if (!$this->db->field_exists($col, 'product_history')) {
				$this->db->query($sql);
			}
		}
	}

	/**
	 * Ensure who/when columns exist for journey approval steps.
	 * payment_aggrements + purchase_requests audit fields.
	 */
	private function _ensure_journey_audit_columns()
	{
		if ($this->db->table_exists('payment_aggrements')) {
			$pa_cols = array(
				'created_by' => "ALTER TABLE `payment_aggrements` ADD `created_by` VARCHAR(255) NULL DEFAULT NULL",
				'created_at' => "ALTER TABLE `payment_aggrements` ADD `created_at` DATETIME NULL DEFAULT NULL",
				'paid_by' => "ALTER TABLE `payment_aggrements` ADD `paid_by` VARCHAR(255) NULL DEFAULT NULL",
				'paid_at' => "ALTER TABLE `payment_aggrements` ADD `paid_at` DATETIME NULL DEFAULT NULL",
				'paid_type' => "ALTER TABLE `payment_aggrements` ADD `paid_type` VARCHAR(32) NULL DEFAULT NULL",
			);
			foreach ($pa_cols as $col => $sql) {
				if (!$this->db->field_exists($col, 'payment_aggrements')) {
					$this->db->query($sql);
				}
			}
		}
		$pr_cols = array(
			'quote_select_by' => "ALTER TABLE `purchase_requests` ADD `quote_select_by` VARCHAR(255) NULL DEFAULT NULL",
			'quote_select_at' => "ALTER TABLE `purchase_requests` ADD `quote_select_at` DATETIME NULL DEFAULT NULL",
			'payment_agree_by' => "ALTER TABLE `purchase_requests` ADD `payment_agree_by` VARCHAR(255) NULL DEFAULT NULL",
			'payment_agree_at' => "ALTER TABLE `purchase_requests` ADD `payment_agree_at` DATETIME NULL DEFAULT NULL",
			'gate_approve_by' => "ALTER TABLE `purchase_requests` ADD `gate_approve_by` VARCHAR(255) NULL DEFAULT NULL",
			'gate_approve_at' => "ALTER TABLE `purchase_requests` ADD `gate_approve_at` DATETIME NULL DEFAULT NULL",
			'gate_received_qty' => "ALTER TABLE `purchase_requests` ADD `gate_received_qty` INT(11) NOT NULL DEFAULT 0",
			// Gate can receive a line across several days. Keep the stock/GRN total
			// separately so every received batch is entered exactly once.
			'grn_received_qty' => "ALTER TABLE `purchase_requests` ADD `grn_received_qty` INT(11) NOT NULL DEFAULT 0",
			'grn_by' => "ALTER TABLE `purchase_requests` ADD `grn_by` VARCHAR(255) NULL DEFAULT NULL",
			'grn_at' => "ALTER TABLE `purchase_requests` ADD `grn_at` DATETIME NULL DEFAULT NULL",
			'cancelled_by' => "ALTER TABLE `purchase_requests` ADD `cancelled_by` VARCHAR(255) NULL DEFAULT NULL",
			'cancelled_at' => "ALTER TABLE `purchase_requests` ADD `cancelled_at` DATETIME NULL DEFAULT NULL",
			'project_id' => "ALTER TABLE `purchase_requests` ADD `project_id` INT(11) NULL DEFAULT NULL",
		);
		foreach ($pr_cols as $col => $sql) {
			if (!$this->db->field_exists($col, 'purchase_requests')) {
				$this->db->query($sql);
			}
		}
		$this->_ensure_gate_receive_table();
	}

	/** Log of partial gate receives (multi-day entries by security). */
	private function _ensure_gate_receive_table()
	{
		if (!$this->db->table_exists('purchase_gate_receives')) {
			$this->db->query("CREATE TABLE `purchase_gate_receives` (
				`id` INT(11) NOT NULL AUTO_INCREMENT,
				`purchase_request_id` INT(11) NOT NULL,
				`purchase_no` VARCHAR(255) NOT NULL,
				`quantity` INT(11) NOT NULL DEFAULT 0,
				`received_by` VARCHAR(255) NULL DEFAULT NULL,
				`received_at` DATETIME NULL DEFAULT NULL,
				`comment` VARCHAR(255) NULL DEFAULT NULL,
				`images_json` TEXT NULL DEFAULT NULL,
				`request_key` VARCHAR(64) NULL DEFAULT NULL,
				`reversed_by` VARCHAR(255) NULL DEFAULT NULL,
				`reversed_at` DATETIME NULL DEFAULT NULL,
				`reversal_reason` VARCHAR(255) NULL DEFAULT NULL,
				PRIMARY KEY (`id`),
				KEY `purchase_request_id` (`purchase_request_id`),
				KEY `purchase_no` (`purchase_no`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8");
		}
		if (!$this->db->field_exists('images_json', 'purchase_gate_receives')) {
			$this->db->query('ALTER TABLE `purchase_gate_receives` ADD `images_json` TEXT NULL DEFAULT NULL');
		}
		if (!$this->db->field_exists('request_key', 'purchase_gate_receives')) {
			$this->db->query('ALTER TABLE `purchase_gate_receives` ADD `request_key` VARCHAR(64) NULL DEFAULT NULL');
		}
		$reverse_cols = array(
			'reversed_by' => 'ALTER TABLE `purchase_gate_receives` ADD `reversed_by` VARCHAR(255) NULL DEFAULT NULL',
			'reversed_at' => 'ALTER TABLE `purchase_gate_receives` ADD `reversed_at` DATETIME NULL DEFAULT NULL',
			'reversal_reason' => 'ALTER TABLE `purchase_gate_receives` ADD `reversal_reason` VARCHAR(255) NULL DEFAULT NULL',
		);
		foreach ($reverse_cols as $col => $sql) {
			if (!$this->db->field_exists($col, 'purchase_gate_receives')) $this->db->query($sql);
		}
		if ($this->db->table_exists('products') && !$this->db->field_exists('gate_receive_id', 'products')) {
			$this->db->query('ALTER TABLE `products` ADD `gate_receive_id` INT(11) NULL DEFAULT NULL, ADD KEY `gate_receive_id` (`gate_receive_id`)');
		}
	}

	private function _auth_user()
	{
		$token = isset($_SERVER['HTTP_X_POS_TOKEN']) ? $_SERVER['HTTP_X_POS_TOKEN'] : '';
		if ($token === '' && isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/Bearer\\s+(\\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
			$token = $m[1];
		}
		if ($token === '') $token = $this->input->get_request_header('X-Pos-Token', TRUE);
		if (!$token) return null;
		$row = $this->db->get_where('pos_api_tokens', array('token' => $token))->row_array();
		if (!$row || strtotime($row['expires_at']) < time()) return null;
		return $this->db->get_where('users', array('user_id' => $row['user_id'], 'status' => '1'))->row_array();
	}

	private function _access()
	{
		if ($this->access_row !== null) return $this->access_row;
		$uid = (int)$this->current_user['user_id'];
		$row = $this->db->query('SELECT * FROM access WHERE user_id = ? LIMIT 1', array($uid))->row_array();
		$this->access_row = $row ? $row : array();
		return $this->access_row;
	}

	private function _is_admin()
	{
		return isset($this->current_user['role']) && $this->current_user['role'] === 'Admin';
	}

	private function _can_inventory()
	{
		if ($this->_is_admin()) return true;
		$row = $this->_access();
		return $row && !empty($row['inventory']);
	}

	/** Construction module users — PR journey from project pages without full inventory menu. */
	private function _can_construction()
	{
		return $this->_access_flag('construction_sidebar')
			|| $this->_access_flag('construction_site_expense')
			|| $this->_access_flag('construction_projects');
	}

	private function _can_use_inventory_api()
	{
		return $this->_can_inventory() || $this->_can_construction();
	}

	/** Campuses used on construction projects (for PR create/list when user has no inventory_campuses). */
	private function _construction_campus_ids()
	{
		if (!$this->db->table_exists('construction_projects')) return array();
		$ids = array();
		foreach ($this->db->query(
			'SELECT DISTINCT campus_id FROM construction_projects WHERE campus_id IS NOT NULL AND campus_id > 0'
		)->result_array() as $row) {
			$ids[] = (int)$row['campus_id'];
		}
		return array_values(array_unique($ids));
	}

	private function _assert_construction_project_access($project_id)
	{
		$project_id = (int)$project_id;
		if ($project_id <= 0) return;
		if ($this->_is_admin() || $this->_can_inventory()) return;
		if (!$this->_can_construction()) {
			$this->_json(array('success' => false, 'message' => 'No construction access'), 403);
		}
		if (!$this->db->table_exists('construction_projects')) {
			$this->_json(array('success' => false, 'message' => 'Project not found'), 404);
		}
		$p = $this->db->get_where('construction_projects', array('id' => $project_id))->row_array();
		if (!$p) {
			$this->_json(array('success' => false, 'message' => 'Project not found'), 404);
		}
		$campus_id = (int)(isset($p['campus_id']) ? $p['campus_id'] : 0);
		$allowed = $this->_inventory_campus_ids();
		if ($campus_id > 0 && count($allowed) && !in_array($campus_id, $allowed, true)) {
			$this->_json(array('success' => false, 'message' => 'No access to this project campus'), 403);
		}
	}

	private function _inventory_campus_ids()
	{
		if ($this->inventory_campus_ids !== null) return $this->inventory_campus_ids;
		$ids = array();
		if ($this->_is_admin()) {
			// Raw query — never use query-builder here (it corrupts in-flight selects)
			foreach ($this->db->query('SELECT campus_id FROM campuses WHERE status = 1')->result_array() as $c) {
				$ids[] = (int)$c['campus_id'];
			}
		} else {
			$row = $this->_access();
			if ($row && !empty($row['inventory_campuses'])) {
				foreach (explode(',', $row['inventory_campuses']) as $id) {
					$id = (int)trim($id);
					if ($id > 0) $ids[] = $id;
				}
			}
			if ($this->_can_construction()) {
				$ids = array_merge($ids, $this->_construction_campus_ids());
			}
		}
		$this->inventory_campus_ids = array_values(array_unique($ids));
		return $this->inventory_campus_ids;
	}

	private function _pr_campus_ids()
	{
		if ($this->pr_campus_ids !== null) return $this->pr_campus_ids;
		if ($this->_is_admin()) {
			$this->pr_campus_ids = $this->_inventory_campus_ids();
			return $this->pr_campus_ids;
		}
		$row = $this->_access();
		$ids = array();
		if ($row && !empty($row['product_request_approval_campuses'])) {
			foreach (explode(',', $row['product_request_approval_campuses']) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $ids[] = $id;
			}
		}
		if (!count($ids)) $ids = $this->_inventory_campus_ids();
		$this->pr_campus_ids = array_values(array_unique($ids));
		return $this->pr_campus_ids;
	}

	/** Permission-only check — does not touch query builder */
	private function _assert_campus_access($campus_id, $use_pr = false)
	{
		$campus_id = (int)$campus_id;
		if ($campus_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'campus_id required'), 422);
		}
		if ($this->_is_admin()) return;
		$allowed = $use_pr ? $this->_pr_campus_ids() : $this->_inventory_campus_ids();
		if (!in_array($campus_id, $allowed, true)) {
			$this->_json(array('success' => false, 'message' => 'No access to this campus'), 403);
		}
	}

	/** Apply campus WHERE on the current SELECT — safe: campus ids are cached */
	private function _apply_campus_filter($column, $campus_id = 0, $use_pr = false)
	{
		$allowed = $use_pr ? $this->_pr_campus_ids() : $this->_inventory_campus_ids();
		$campus_id = (int)$campus_id;
		if ($campus_id > 0) {
			if (!$this->_is_admin() && !in_array($campus_id, $allowed, true)) {
				$this->_json(array('success' => false, 'message' => 'No access to this campus'), 403);
			}
			$this->db->where($column, $campus_id);
		} elseif (!$this->_is_admin()) {
			if (!count($allowed)) {
				$this->db->where('1 = 0', null, false);
			} else {
				$this->db->where_in($column, $allowed);
			}
		}
	}

	private function _img_url($file)
	{
		$file = trim((string)$file);
		if ($file === '') return null;
		return rtrim(base_url(), '/') . '/inventory_images/' . str_replace('%2F', '/', rawurlencode($file));
	}

	/**
	 * Build a products INSERT row matching legacy CI schema (many NOT NULL cols, no created_by).
	 */
	private function _product_insert_row($opts)
	{
		$name = '';
		if ($this->current_user) {
			$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		}
		$saleable = !empty($opts['saleable']) ? 1 : 0;
		$consumeable = !empty($opts['consumeable']) ? 1 : 0;
		$returnable = $saleable && !empty($opts['returnable']) ? 1 : 0;
		$expire = !empty($opts['expire']) ? 1 : 0;
		$guarantee = !empty($opts['product_guarantee']) ? 1 : 0;
		$sale_amount = $saleable
			? (isset($opts['sale_amount']) ? $opts['sale_amount'] : 0)
			: '';
		$qr = isset($opts['qr_code']) ? trim((string)$opts['qr_code']) : '';
		if ($qr !== '' && strpos($qr, 'inv_qr-') !== 0) $qr = 'inv_qr-' . $qr;

		$row = array(
			'campus_id' => (int)$opts['campus_id'],
			'room_id' => !empty($opts['room_id']) ? (int)$opts['room_id'] : 0,
			'subroom_id' => !empty($opts['subroom_id']) ? (int)$opts['subroom_id'] : 0,
			'product_name_id' => (int)$opts['product_name_id'],
			'product_image' => isset($opts['product_image']) ? (string)$opts['product_image'] : '',
			'online_product_image' => '',
			'purchase_slip' => isset($opts['purchase_slip']) ? (string)$opts['purchase_slip'] : '',
			'online_purchase_slip' => '',
			'product_quantity' => 1,
			'remaining_quantity' => 1,
			'qr_code' => $qr !== '' ? $qr : null,
			'estimated_price' => isset($opts['estimated_price']) ? (int)$opts['estimated_price'] : 0,
			'product_guarantee' => $guarantee,
			'product_guarantee_start_date' => $guarantee && !empty($opts['product_guarantee_start_date'])
				? $opts['product_guarantee_start_date']
				: '0000-00-00',
			'product_guarantee_end_date' => $guarantee && !empty($opts['product_guarantee_end_date'])
				? $opts['product_guarantee_end_date']
				: '0000-00-00',
			'remarks' => isset($opts['remarks']) ? (string)$opts['remarks'] : '',
			'add_by' => $name !== '' ? $name : 'POS',
			'last_edit' => $name !== '' ? $name : 'POS',
			'clear_by' => '',
			'status' => 1,
			'consumeable' => $consumeable,
			'consume' => 0,
			'consume_reason' => '',
			'saleable' => $saleable,
			'sale_amount' => $sale_amount === '' || $sale_amount === null ? null : (int)round((float)$sale_amount),
			'expire' => $expire,
			'returnable' => $returnable,
			'sold_amount' => '',
			'sold' => 0,
			'purchase_no' => isset($opts['purchase_no']) ? (string)$opts['purchase_no'] : '',
			'user_id' => 0,
			'reponsilble_user_id' => 0,
			'upload_image' => 0,
		);
		if ($this->db->field_exists('expire_date', 'products')) {
			$row['expire_date'] = $expire && !empty($opts['expire_date']) ? $opts['expire_date'] : null;
		}
		return $row;
	}

	/** Next / existing QR number for a product name (legacy getProductQR). */
	private function _next_product_qr($product_name_id = 0)
	{
		$product_name_id = (int)$product_name_id;
		if ($product_name_id > 0) {
			$this->db->limit(1);
			$product = $this->db->get_where('products', array('product_name_id' => $product_name_id))->row_array();
			if ($product && !empty($product['qr_code'])) {
				return str_replace('inv_qr-', '', $product['qr_code']);
			}
		}
		$query = 'SELECT CAST(SUBSTRING(qr_code,8,LENGTH(qr_code)) AS UNSIGNED) as qr_code FROM products WHERE qr_code LIKE "inv_qr-%" ORDER BY qr_code DESC LIMIT 1';
		$number = $this->db->query($query)->row_array();
		$n = $number && isset($number['qr_code']) ? ((int)$number['qr_code'] + 1) : 1;
		return (string)$n;
	}

	private function _purchase_no()
	{
		$query = 'SELECT CAST(SUBSTRING(purchase_no,4,LENGTH(purchase_no)) AS UNSIGNED) as n FROM purchase_requests ORDER BY n DESC LIMIT 1';
		$row = $this->db->query($query)->row_array();
		$n = $row && !empty($row['n']) ? ((int)$row['n'] + 1) : 1;
		return 'PR-' . $n;
	}

	private function _pir_no()
	{
		if (!$this->db->table_exists('require_product_requests')) return 'PIR-1';
		$row = $this->db->query("SELECT request_no FROM require_product_requests ORDER BY request_no DESC LIMIT 1")->row_array();
		if ($row && !empty($row['request_no'])) {
			$n = (int)str_replace('PIR-', '', $row['request_no']) + 1;
			return 'PIR-' . $n;
		}
		return 'PIR-1';
	}

	// ─── Catalog / Products ─────────────────────────────────

	public function stock()
	{
		$this->_ensure_low_stock_alert_column();
		$q = trim((string)$this->input->get('q'));
		$campus_id = (int)$this->input->get('campus_id');
		$room_id = (int)$this->input->get('room_id');
		$subroom_id = (int)$this->input->get('subroom_id');
		// kind: saleable|consumable|returnable|all  (legacy status: available|consumed|sold)
		$type = trim((string)$this->input->get('type'));

		$this->db->select('product_names.product_name_id, product_names.product_name,
			COUNT(products.product_id) as stock,
			MIN(products.product_id) as product_id,
			MIN(products.sale_amount) as sale_amount,
			MAX(NULLIF(products.product_image, "")) as product_image,
			MIN(products.campus_id) as campus_id, MIN(products.room_id) as room_id, MIN(products.subroom_id) as subroom_id,
			MAX(campuses.campus_name) as campus_name, MAX(rooms.room_name) as room_name, MAX(subrooms.subroom_name) as subroom_name,
			MAX(product_names.unit_of_measure) as unit_of_measure,
			SUM(CASE WHEN products.saleable=1 THEN 1 ELSE 0 END) as saleable_count,
			SUM(CASE WHEN products.consumeable=1 THEN 1 ELSE 0 END) as consumeable_count,
			SUM(CASE WHEN products.returnable=1 THEN 1 ELSE 0 END) as returnable_count,
			SUM(CASE WHEN products.consume=1 THEN 1 ELSE 0 END) as consume_count,
			SUM(CASE WHEN products.sold=1 THEN 1 ELSE 0 END) as sold_count', false);
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'inner');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where('products.status', 1);
		$this->_apply_campus_filter('products.campus_id', $campus_id);
		if ($room_id > 0) $this->db->where('products.room_id', $room_id);
		if ($subroom_id > 0) $this->db->where('products.subroom_id', $subroom_id);

		if ($type === 'consumed') {
			$this->db->where(array('products.consume' => 1, 'products.sold' => 0));
		} elseif ($type === 'sold') {
			$this->db->where(array('products.sold' => 1, 'products.consume' => 0));
		} else {
			// Kind filters (saleable|consumable|returnable|all|available) = in-stock units only.
			$this->db->where(array('products.sold' => 0, 'products.consume' => 0));
			if ($type === 'saleable') {
				$this->db->where('products.saleable', 1);
			} elseif ($type === 'consumable' || $type === 'consumeable') {
				$this->db->where('products.consumeable', 1);
			} elseif ($type === 'returnable') {
				$this->db->where('products.returnable', 1);
			}
		}
		if ($q !== '') $this->db->like('product_names.product_name', $q);
		$this->db->group_by(array('products.product_name_id', 'products.campus_id', 'products.room_id', 'products.subroom_id'));
		$this->db->order_by('product_names.product_name', 'ASC');
		$this->db->limit(500);
		$rows = $this->db->get()->result_array();
		// Build the full product-name hierarchy once so the client can display a
		// product at any nesting depth (root → child → grandchild → ...).
		$name_rows = $this->db->select('product_name_id, product_name, sub_of')
			->from('product_names')
			->get()
			->result_array();
		$name_map = array();
		foreach ($name_rows as $name_row) {
			$name_map[(int)$name_row['product_name_id']] = $name_row;
		}
		foreach ($rows as &$row) {
			$row['image_url'] = $this->_img_url(isset($row['product_image']) ? $row['product_image'] : '');
			$path = array();
			$seen = array();
			$current_id = (int)$row['product_name_id'];
			while ($current_id > 0 && isset($name_map[$current_id]) && empty($seen[$current_id])) {
				$seen[$current_id] = true;
				$current = $name_map[$current_id];
				array_unshift($path, (string)$current['product_name']);
				$current_id = isset($current['sub_of']) ? (int)$current['sub_of'] : 0;
			}
			$row['product_path'] = $path;
		}
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function stock_units()
	{
		$this->_ensure_low_stock_alert_column();
		$product_name_id = (int)$this->input->get('product_name_id');
		$campus_id = (int)$this->input->get('campus_id');
		$room_id = (int)$this->input->get('room_id');
		$subroom_id = (int)$this->input->get('subroom_id');
		if (!$product_name_id) $this->_json(array('success' => false, 'message' => 'product_name_id required'), 422);

		$this->db->select('products.*, campuses.campus_name, rooms.room_name, subrooms.subroom_name, product_names.product_name, product_names.unit_of_measure');
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'left');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where('products.product_name_id', $product_name_id);
		$this->db->where('products.status', 1);
		$this->_apply_campus_filter('products.campus_id', $campus_id);
		if ($room_id > 0) $this->db->where('products.room_id', $room_id);
		if ($subroom_id > 0) $this->db->where('products.subroom_id', $subroom_id);
		$type = trim((string)$this->input->get('type'));
		if ($type === 'consumed') {
			$this->db->where(array('products.consume' => 1, 'products.sold' => 0));
		} elseif ($type === 'sold') {
			$this->db->where(array('products.sold' => 1, 'products.consume' => 0));
		} elseif ($type === '' || $type === 'available' || $type === 'all' || $type === 'saleable' || $type === 'consumable' || $type === 'consumeable' || $type === 'returnable') {
			$this->db->where(array('products.sold' => 0, 'products.consume' => 0));
		}
		$this->db->order_by('products.product_id', 'DESC');
		$this->db->limit(200);
		$rows = $this->db->get()->result_array();
		foreach ($rows as &$row) {
			$row['image_url'] = $this->_img_url(isset($row['product_image']) ? $row['product_image'] : '');
		}
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function next_qr()
	{
		$product_name_id = (int)$this->input->get('product_name_id');
		$code = $this->_next_product_qr($product_name_id);
		$this->_json(array('success' => true, 'qr_code' => $code));
	}

	/** Upload product_image / purchase_slip into inventory_images/ */
	public function upload_file()
	{
		$filename = '';
		$this->load->library('s3_direct_storage');
		if (!empty($_FILES['file']['name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
			$ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
			$allowed = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx');
			if (!in_array($ext, $allowed)) {
				$this->_json(array('success' => false, 'message' => 'Only image, PDF, Word or Excel files allowed'), 422);
			}
			if ($_FILES['file']['size'] > 8 * 1024 * 1024) {
				$this->_json(array('success' => false, 'message' => 'Max 8MB file'), 422);
			}
			$filename = 'inv_' . date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
			$filename = $this->s3_direct_storage->put_uploaded_file('file', 'inventory_images', $filename);
			if ($filename === false) {
				$this->_json(array('success' => false, 'message' => $this->s3_direct_storage->last_error()), 500);
			}
		} else {
			$body = $this->_body();
			$b64 = isset($body['file_base64']) ? $body['file_base64'] : '';
			if ($b64 === '') {
				$this->_json(array('success' => false, 'message' => 'No file uploaded'), 422);
			}
			$ext = 'jpg';
			if (preg_match('#^data:([\w/+.-]+);base64,#', $b64, $m)) {
				$mime = strtolower($m[1]);
				if (strpos($mime, 'png') !== false) $ext = 'png';
				elseif (strpos($mime, 'gif') !== false) $ext = 'gif';
				elseif (strpos($mime, 'webp') !== false) $ext = 'webp';
				elseif (strpos($mime, 'pdf') !== false) $ext = 'pdf';
				$b64 = substr($b64, strpos($b64, ',') + 1);
			}
			$bin = base64_decode($b64);
			if ($bin === false || strlen($bin) < 10) {
				$this->_json(array('success' => false, 'message' => 'Invalid file data'), 422);
			}
			$filename = 'inv_' . date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
			$filename = $this->s3_direct_storage->put_contents($bin, 'inventory_images', $filename, isset($mime) ? $mime : 'application/octet-stream');
			if ($filename === false) {
				$this->_json(array('success' => false, 'message' => $this->s3_direct_storage->last_error()), 500);
			}
		}

		$this->_json(array(
			'success' => true,
			'filename' => $filename,
			'url' => $this->_img_url($filename),
		));
	}

	public function add_stock()
	{
		$body = $this->_body();
		$product_name_id = (int)(isset($body['product_name_id']) ? $body['product_name_id'] : 0);
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$room_id = (int)(isset($body['room_id']) ? $body['room_id'] : 0);
		$subroom_id = (int)(isset($body['subroom_id']) ? $body['subroom_id'] : 0);
		$qty = max(1, (int)(isset($body['quantity']) ? $body['quantity'] : 1));
		$estimated_price = isset($body['estimated_price']) ? (int)$body['estimated_price'] : 0;
		$saleable = !empty($body['saleable']) ? 1 : 0;
		$consumeable = !empty($body['consumeable']) || !empty($body['consumable']) ? 1 : 0;
		$returnable = $saleable && !empty($body['returnable']) ? 1 : 0;
		$sale_amount = $saleable && isset($body['sale_amount']) ? (float)$body['sale_amount'] : 0;
		$expire = !empty($body['expire']) ? 1 : 0;
		$expire_date = $expire && !empty($body['expire_date']) ? trim($body['expire_date']) : null;
		$guarantee = !empty($body['product_guarantee']) ? 1 : 0;
		$g_start = $guarantee && !empty($body['product_guarantee_start_date'])
			? trim($body['product_guarantee_start_date']) : '0000-00-00';
		$g_end = $guarantee && !empty($body['product_guarantee_end_date'])
			? trim($body['product_guarantee_end_date']) : '0000-00-00';
		$remarks = isset($body['remarks']) ? trim($body['remarks']) : '';
		$qr = isset($body['qr_code']) ? trim($body['qr_code']) : '';
		$image = isset($body['product_image']) ? trim($body['product_image']) : '';
		$slip = isset($body['purchase_slip']) ? trim($body['purchase_slip']) : '';

		if (!$product_name_id || !$campus_id) {
			$this->_json(array('success' => false, 'message' => 'Product name and campus required'), 422);
		}
		if ($room_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Room is required'), 422);
		}
		if ($estimated_price < 1) {
			$this->_json(array('success' => false, 'message' => 'Estimated purchased price is required (1 unit)'), 422);
		}
		if ($saleable && $sale_amount < 1) {
			$this->_json(array('success' => false, 'message' => 'Sale amount is required for saleable items'), 422);
		}
		if ($expire && !$expire_date) {
			$this->_json(array('success' => false, 'message' => 'Expire date is required'), 422);
		}
		$this->_assert_campus_access($campus_id);

		if ($qr === '') {
			$qr = $this->_next_product_qr($product_name_id);
		}

		for ($i = 0; $i < $qty; $i++) {
			$this->db->insert('products', $this->_product_insert_row(array(
				'product_name_id' => $product_name_id,
				'campus_id' => $campus_id,
				'room_id' => $room_id,
				'subroom_id' => $subroom_id,
				'estimated_price' => $estimated_price,
				'sale_amount' => $sale_amount,
				'saleable' => $saleable,
				'consumeable' => $consumeable,
				'returnable' => $returnable,
				'expire' => $expire,
				'expire_date' => $expire_date,
				'product_guarantee' => $guarantee,
				'product_guarantee_start_date' => $g_start,
				'product_guarantee_end_date' => $g_end,
				'remarks' => $remarks,
				'qr_code' => $qr,
				'product_image' => $image,
				'purchase_slip' => $slip,
			)));
		}
		$this->_json(array('success' => true, 'message' => 'Stock added', 'quantity' => $qty, 'qr_code' => $qr));
	}

	public function consume()
	{
		$this->_require_inventory_product_action('inventory_consume_item', 'Consume item');
		$body = $this->_body();
		$reason = isset($body['consume_reason']) ? trim((string)$body['consume_reason']) : '';
		$qty = isset($body['quantity']) ? max(1, (int)$body['quantity']) : 0;
		$seed_id = (int)(isset($body['product_id']) ? $body['product_id'] : 0);

		// Legacy modal: product_id + quantity (+ reason) at same location
		if ($seed_id > 0 && $qty > 0) {
			$seed = $this->db->get_where('products', array('product_id' => $seed_id))->row_array();
			if (!$seed) $this->_json(array('success' => false, 'message' => 'Product not found'), 404);
			$this->_assert_campus_access((int)$seed['campus_id']);
			$updated = 0;
			for ($i = 0; $i < $qty; $i++) {
				$this->db->limit(1);
				$unit = $this->db->get_where('products', array(
					'product_name_id' => $seed['product_name_id'],
					'campus_id' => $seed['campus_id'],
					'room_id' => $seed['room_id'],
					'subroom_id' => $seed['subroom_id'],
					'sold' => 0,
					'consume' => 0,
					'status' => 1,
					'consumeable' => 1,
				))->row_array();
				if (!$unit) break;
				$upd = array(
					'consume' => 1,
					'consume_date' => date('Y-m-d'),
				);
				if ($this->db->field_exists('consume_reason', 'products')) {
					$upd['consume_reason'] = $reason;
				}
				$this->db->where('product_id', $unit['product_id'])->update('products', $upd);
				$updated++;
			}
			if ($updated < 1) {
				$this->_json(array('success' => false, 'message' => 'No consumable stock at this location'), 422);
			}
			$this->_json(array('success' => true, 'updated' => $updated));
		}

		$ids = isset($body['product_ids']) && is_array($body['product_ids']) ? $body['product_ids'] : array();
		if (!count($ids) && $seed_id > 0) $ids = array($seed_id);
		if (!count($ids)) $this->_json(array('success' => false, 'message' => 'product_ids required'), 422);

		$upd = array('consume' => 1, 'consume_date' => date('Y-m-d'));
		if ($this->db->field_exists('consume_reason', 'products') && $reason !== '') {
			$upd['consume_reason'] = $reason;
		}
		$this->db->where_in('product_id', array_map('intval', $ids));
		// Only consumable units can be marked consumed (legacy Inventory rule).
		$this->db->where(array('sold' => 0, 'consume' => 0, 'status' => 1, 'consumeable' => 1));
		$this->db->update('products', $upd);
		$updated = $this->db->affected_rows();
		if ($updated < 1) {
			$this->_json(array('success' => false, 'message' => 'Only consumable units can be consumed'), 422);
		}
		$this->_json(array('success' => true, 'updated' => $updated));
	}

	/** Single product row for edit form */
	public function product_detail()
	{
		$id = (int)$this->input->get('product_id');
		if (!$id) $this->_json(array('success' => false, 'message' => 'product_id required'), 422);
		$this->db->select('products.*, campuses.campus_name, rooms.room_name, subrooms.subroom_name, product_names.product_name');
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'left');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where('products.product_id', $id);
		$row = $this->db->get()->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$this->_assert_campus_access((int)$row['campus_id']);
		$row['image_url'] = $this->_img_url(isset($row['product_image']) ? $row['product_image'] : '');
		$row['slip_url'] = $this->_img_url(isset($row['purchase_slip']) ? $row['purchase_slip'] : '');
		$this->_json(array('success' => true, 'data' => $row));
	}

	/**
	 * Update product fields (legacy edit_product / edit_bulk_products).
	 * bulk=1 updates all units at same name+campus+room+subroom.
	 */
	public function update_product()
	{
		$this->_require_inventory_product_action('inventory_edit_item', 'Edit item');
		$body = $this->_body();
		$id = (int)(isset($body['product_id']) ? $body['product_id'] : 0);
		if (!$id) $this->_json(array('success' => false, 'message' => 'product_id required'), 422);
		$seed = $this->db->get_where('products', array('product_id' => $id))->row_array();
		if (!$seed) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$this->_assert_campus_access((int)$seed['campus_id']);

		$guarantee = !empty($body['product_guarantee']) ? 1 : 0;
		$saleable = !empty($body['saleable']) ? 1 : 0;
		$expire = !empty($body['expire']) ? 1 : 0;
		$consumeable = !empty($body['consumeable']) ? 1 : 0;
		$returnable = $saleable ? (!empty($body['returnable']) ? 1 : 0) : 0;
		$sale_amount = $saleable ? (int)(isset($body['sale_amount']) ? $body['sale_amount'] : 0) : 0;
		$estimated_price = (int)(isset($body['estimated_price']) ? $body['estimated_price'] : $seed['estimated_price']);
		$remarks = isset($body['remarks']) ? trim((string)$body['remarks']) : (string)$seed['remarks'];

		$data = array(
			'estimated_price' => $estimated_price,
			'product_guarantee' => $guarantee,
			'product_guarantee_start_date' => $guarantee ? (isset($body['product_guarantee_start_date']) ? $body['product_guarantee_start_date'] : $seed['product_guarantee_start_date']) : '0000-00-00',
			'product_guarantee_end_date' => $guarantee ? (isset($body['product_guarantee_end_date']) ? $body['product_guarantee_end_date'] : $seed['product_guarantee_end_date']) : '0000-00-00',
			'remarks' => $remarks,
			'consumeable' => $consumeable,
			'saleable' => $saleable,
			'sale_amount' => $sale_amount,
			'returnable' => $returnable,
			'expire' => $expire,
			'expire_date' => $expire ? (isset($body['expire_date']) ? $body['expire_date'] : $seed['expire_date']) : null,
			'last_edit' => $this->_actor_name(),
		);

		$bulk = !empty($body['bulk']);
		// Images only on single-unit edit (legacy)
		if (!$bulk) {
			if (isset($body['product_image']) && $body['product_image'] !== '') {
				$data['product_image'] = $body['product_image'];
			}
			if (isset($body['purchase_slip']) && $body['purchase_slip'] !== '') {
				$data['purchase_slip'] = $body['purchase_slip'];
			}
		}

		if ($bulk) {
			$this->db->where(array(
				'campus_id' => $seed['campus_id'],
				'room_id' => $seed['room_id'],
				'subroom_id' => $seed['subroom_id'],
				'product_name_id' => $seed['product_name_id'],
			))->update('products', $data);
		} else {
			$this->db->where('product_id', $id)->update('products', $data);
		}
		$this->_json(array('success' => true, 'updated' => $this->db->affected_rows(), 'bulk' => $bulk ? 1 : 0));
	}

	/** Match room_id / subroom_id with 0 and NULL equivalent (legacy inventory). */
	private function _location_room_sub_where($alias, $room_id, $subroom_id)
	{
		$a = $alias !== '' ? rtrim($alias, '.') . '.' : '';
		$room_id = (int)$room_id;
		$subroom_id = (int)$subroom_id;
		if ($room_id > 0) {
			$this->db->where($a . 'room_id', $room_id);
		} else {
			$this->db->group_start();
			$this->db->where($a . 'room_id', 0);
			$this->db->or_where($a . 'room_id IS NULL', null, false);
			$this->db->group_end();
		}
		if ($subroom_id > 0) {
			$this->db->where($a . 'subroom_id', $subroom_id);
		} else {
			$this->db->group_start();
			$this->db->where($a . 'subroom_id', 0);
			$this->db->or_where($a . 'subroom_id IS NULL', null, false);
			$this->db->group_end();
		}
	}

	/**
	 * Move history for a stock card: includes sibling units at the same location
	 * and from-location snapshots for the product name (bulk/cross-campus moves).
	 * Returns grouped rows with quantity, from/to campus-room-subroom.
	 */
	private function _move_history_rows($seed_product_id)
	{
		$this->_ensure_product_history_move_columns();
		$id = (int)$seed_product_id;
		$seed = $this->db->get_where('products', array('product_id' => $id))->row_array();
		if (!$seed) return null;

		$unit_ids = array($id);
		$this->db->select('product_id');
		$this->db->from('products');
		$this->db->where('product_name_id', (int)$seed['product_name_id']);
		$this->db->where('campus_id', (int)$seed['campus_id']);
		$this->_location_room_sub_where('products', (int)$seed['room_id'], (int)$seed['subroom_id']);
		foreach ($this->db->get()->result_array() as $row) {
			$unit_ids[] = (int)$row['product_id'];
		}
		$unit_ids = array_values(array_unique(array_filter($unit_ids)));

		$this->db->select(
			'product_history.*,
			fc.campus_name AS from_campus_name,
			fr.room_name AS from_room_name,
			fs.subroom_name AS from_subroom_name,
			tc.campus_name AS to_campus_name,
			tr.room_name AS to_room_name,
			ts.subroom_name AS to_subroom_name',
			false
		);
		$this->db->from('product_history');
		$this->db->join('campuses fc', 'fc.campus_id = product_history.campus_id', 'left');
		$this->db->join('rooms fr', 'fr.room_id = product_history.room_id', 'left');
		$this->db->join('subrooms fs', 'fs.subroom_id = product_history.subroom_id', 'left');
		if ($this->db->field_exists('to_campus_id', 'product_history')) {
			$this->db->join('campuses tc', 'tc.campus_id = product_history.to_campus_id', 'left');
			$this->db->join('rooms tr', 'tr.room_id = product_history.to_room_id', 'left');
			$this->db->join('subrooms ts', 'ts.subroom_id = product_history.to_subroom_id', 'left');
		}
		$this->db->group_start();
		$this->db->where_in('product_history.product_id', $unit_ids);
		$this->db->or_group_start();
		$this->db->where('product_history.product_name_id', (int)$seed['product_name_id']);
		$this->db->where('product_history.campus_id', (int)$seed['campus_id']);
		$this->_location_room_sub_where('product_history', (int)$seed['room_id'], (int)$seed['subroom_id']);
		$this->db->group_end();
		$this->db->group_end();
		$this->db->order_by('product_history.created_at', 'DESC');
		$rows = $this->db->get()->result_array();

		$rows = $this->_enrich_move_history_rows($rows);
		return $this->_group_move_history_rows($rows);
	}

	/** Load id => name maps for campuses, rooms, subrooms. */
	private function _inventory_location_name_maps()
	{
		$maps = array('campus' => array(), 'room' => array(), 'subroom' => array());
		foreach ($this->db->get('campuses')->result_array() as $c) {
			$maps['campus'][(int)$c['campus_id']] = $c['campus_name'];
		}
		foreach ($this->db->get('rooms')->result_array() as $r) {
			$maps['room'][(int)$r['room_id']] = $r['room_name'];
		}
		foreach ($this->db->get('subrooms')->result_array() as $s) {
			$maps['subroom'][(int)$s['subroom_id']] = $s['subroom_name'];
		}
		return $maps;
	}

	private function _location_name_from_maps($maps, $campus_id, $room_id, $subroom_id)
	{
		$campus_id = (int)$campus_id;
		$room_id = (int)$room_id;
		$subroom_id = (int)$subroom_id;
		return array(
			'campus_name' => isset($maps['campus'][$campus_id]) ? $maps['campus'][$campus_id] : '',
			'room_name' => $room_id > 0 && isset($maps['room'][$room_id]) ? $maps['room'][$room_id] : '',
			'subroom_name' => $subroom_id > 0 && isset($maps['subroom'][$subroom_id]) ? $maps['subroom'][$subroom_id] : '',
		);
	}

	/**
	 * Legacy rows only stored from-location. Infer to-location by chaining per product_id,
	 * then persist to_* columns when missing.
	 */
	private function _enrich_move_history_rows($rows)
	{
		if (!count($rows)) return $rows;
		$this->_ensure_product_history_move_columns();

		$product_ids = array();
		foreach ($rows as $r) {
			if (!empty($r['product_id'])) $product_ids[] = (int)$r['product_id'];
		}
		$product_ids = array_values(array_unique($product_ids));
		if (!count($product_ids)) return $rows;

		$chains = array();
		$this->db->from('product_history');
		$this->db->where_in('product_id', $product_ids);
		$this->db->order_by('created_at', 'ASC');
		if ($this->db->field_exists('product_history_id', 'product_history')) {
			$this->db->order_by('product_history_id', 'ASC');
		} elseif ($this->db->field_exists('id', 'product_history')) {
			$this->db->order_by('id', 'ASC');
		}
		foreach ($this->db->get()->result_array() as $ev) {
			$pid = (int)$ev['product_id'];
			if (!isset($chains[$pid])) $chains[$pid] = array();
			$chains[$pid][] = $ev;
		}

		$products = array();
		$this->db->select('product_id, campus_id, room_id, subroom_id');
		$this->db->where_in('product_id', $product_ids);
		foreach ($this->db->get('products')->result_array() as $p) {
			$products[(int)$p['product_id']] = $p;
		}

		$maps = $this->_inventory_location_name_maps();
		$pk_col = $this->db->field_exists('product_history_id', 'product_history') ? 'product_history_id' : 'id';
		$updates = array();

		foreach ($rows as &$row) {
			$pid = (int)$row['product_id'];
			$has_to = !empty($row['to_campus_id']);
			if (!$has_to && isset($chains[$pid])) {
				$to_campus = 0;
				$to_room = 0;
				$to_sub = 0;
				$events = $chains[$pid];
				$idx = -1;
				$row_pk = isset($row[$pk_col]) ? (int)$row[$pk_col] : 0;
				foreach ($events as $i => $ev) {
					$ev_pk = isset($ev[$pk_col]) ? (int)$ev[$pk_col] : 0;
					if ($row_pk > 0 && $ev_pk === $row_pk) {
						$idx = $i;
						break;
					}
					if ($row_pk <= 0 && isset($row['created_at']) && $row['created_at'] === $ev['created_at']
						&& (int)$row['campus_id'] === (int)$ev['campus_id']) {
						$idx = $i;
						break;
					}
				}
				if ($idx >= 0) {
					if ($idx + 1 < count($events)) {
						$next = $events[$idx + 1];
						$to_campus = (int)$next['campus_id'];
						$to_room = (int)$next['room_id'];
						$to_sub = (int)$next['subroom_id'];
					} elseif (isset($products[$pid])) {
						$to_campus = (int)$products[$pid]['campus_id'];
						$to_room = (int)$products[$pid]['room_id'];
						$to_sub = (int)$products[$pid]['subroom_id'];
					}
				}
				if ($to_campus > 0) {
					$row['to_campus_id'] = $to_campus;
					$row['to_room_id'] = $to_room;
					$row['to_subroom_id'] = $to_sub;
					if ($row_pk > 0) {
						$updates[$row_pk] = array(
							'to_campus_id' => $to_campus,
							'to_room_id' => $to_room,
							'to_subroom_id' => $to_sub,
						);
					}
				}
			}
			if (!empty($row['to_campus_id'])) {
				$names = $this->_location_name_from_maps(
					$maps,
					$row['to_campus_id'],
					isset($row['to_room_id']) ? $row['to_room_id'] : 0,
					isset($row['to_subroom_id']) ? $row['to_subroom_id'] : 0
				);
				$row['to_campus_name'] = $names['campus_name'];
				$row['to_room_name'] = $names['room_name'];
				$row['to_subroom_name'] = $names['subroom_name'];
			}
		}
		unset($row);

		if (count($updates) && $this->db->field_exists('to_campus_id', 'product_history')) {
			foreach ($updates as $pk => $upd) {
				$this->db->where($pk_col, (int)$pk)->update('product_history', $upd);
			}
		}

		return $rows;
	}

	/** Build grouping key for move history rows (batch id or legacy snapshot). */
	private function _move_history_group_key($r)
	{
		$batch = isset($r['move_batch_id']) ? trim((string)$r['move_batch_id']) : '';
		if ($batch !== '') return 'batch_' . $batch;
		return 'grp_' . md5(
			(isset($r['created_at']) ? $r['created_at'] : '') . '|'
			. (int)(isset($r['campus_id']) ? $r['campus_id'] : 0) . '|'
			. (int)(isset($r['room_id']) ? $r['room_id'] : 0) . '|'
			. (int)(isset($r['subroom_id']) ? $r['subroom_id'] : 0) . '|'
			. (int)(isset($r['to_campus_id']) ? $r['to_campus_id'] : 0) . '|'
			. (int)(isset($r['to_room_id']) ? $r['to_room_id'] : 0) . '|'
			. (int)(isset($r['to_subroom_id']) ? $r['to_subroom_id'] : 0) . '|'
			. (isset($r['added_by']) ? $r['added_by'] : '')
		);
	}

	/** Collapse per-unit history into batch rows with quantity. */
	private function _group_move_history_rows($rows)
	{
		$groups = array();
		foreach ($rows as $r) {
			$batch = $this->_move_history_group_key($r);
			if (!isset($groups[$batch])) {
				$groups[$batch] = array(
					'quantity' => 0,
					'from_campus_name' => isset($r['from_campus_name']) ? $r['from_campus_name'] : (isset($r['campus_name']) ? $r['campus_name'] : ''),
					'from_room_name' => isset($r['from_room_name']) ? $r['from_room_name'] : (isset($r['room_name']) ? $r['room_name'] : ''),
					'from_subroom_name' => isset($r['from_subroom_name']) ? $r['from_subroom_name'] : (isset($r['subroom_name']) ? $r['subroom_name'] : ''),
					'to_campus_name' => isset($r['to_campus_name']) ? $r['to_campus_name'] : '',
					'to_room_name' => isset($r['to_room_name']) ? $r['to_room_name'] : '',
					'to_subroom_name' => isset($r['to_subroom_name']) ? $r['to_subroom_name'] : '',
					'added_by' => isset($r['added_by']) ? $r['added_by'] : '',
					'created_at' => isset($r['created_at']) ? $r['created_at'] : '',
					'campus_name' => isset($r['from_campus_name']) ? $r['from_campus_name'] : (isset($r['campus_name']) ? $r['campus_name'] : ''),
					'room_name' => isset($r['from_room_name']) ? $r['from_room_name'] : (isset($r['room_name']) ? $r['room_name'] : ''),
					'subroom_name' => isset($r['from_subroom_name']) ? $r['from_subroom_name'] : (isset($r['subroom_name']) ? $r['subroom_name'] : ''),
				);
			}
			$groups[$batch]['quantity']++;
		}
		$out = array_values($groups);
		usort($out, function ($a, $b) {
			return strcmp((string)$b['created_at'], (string)$a['created_at']);
		});
		return $out;
	}

	/** Move history for a unit (legacy getProductHistory) */
	public function move_history()
	{
		$this->_require_inventory_product_action('inventory_view_move_history', 'Move history');
		$id = (int)$this->input->get('product_id');
		if (!$id) $this->_json(array('success' => false, 'message' => 'product_id required'), 422);
		$seed = $this->db->get_where('products', array('product_id' => $id))->row_array();
		if (!$seed) $this->_json(array('success' => false, 'message' => 'Product not found'), 404);
		$this->_assert_campus_access((int)$seed['campus_id']);
		if (!$this->db->table_exists('product_history')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$rows = $this->_move_history_rows($id);
		if ($rows === null) $this->_json(array('success' => false, 'message' => 'Product not found'), 404);
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/** Recent consume history for same product name + campus (legacy getProductConsumeHistory) */
	public function consume_history()
	{
		$this->_require_inventory_product_action('inventory_view_consume_history', 'Consume history');
		$id = (int)$this->input->get('product_id');
		if (!$id) $this->_json(array('success' => false, 'message' => 'product_id required'), 422);
		$seed = $this->db->get_where('products', array('product_id' => $id))->row_array();
		if (!$seed) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$this->_assert_campus_access((int)$seed['campus_id']);
		$this->db->select('products.product_id, products.consume_date, products.consume_reason,
			campuses.campus_name, rooms.room_name, subrooms.subroom_name');
		$this->db->from('products');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where(array(
			'products.product_name_id' => $seed['product_name_id'],
			'products.campus_id' => $seed['campus_id'],
			'products.consume' => 1,
		));
		$this->db->order_by('products.consume_date', 'DESC');
		$this->db->limit(20);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	// ─── Product names ──────────────────────────────────────

	private function _ensure_low_stock_alert_column()
	{
		if ($this->db->table_exists('product_names')
			&& !$this->db->field_exists('low_stock_alert_qty', 'product_names')) {
			$this->db->query(
				"ALTER TABLE `product_names`
				 ADD `low_stock_alert_qty` INT NOT NULL DEFAULT 0"
			);
		}
		if ($this->db->table_exists('product_names')
			&& !$this->db->field_exists('unit_of_measure', 'product_names')) {
			$this->db->query(
				"ALTER TABLE `product_names`
				 ADD `unit_of_measure` VARCHAR(40) NOT NULL DEFAULT 'Piece'"
			);
		}
	}

	/**
	 * Overall low-stock alerts (all unit kinds, not just saleable).
	 * GET low_stock_alerts?campus_id=&q=
	 */
	public function low_stock_alerts()
	{
		$this->_ensure_low_stock_alert_column();
		$campus_id = (int)$this->input->get('campus_id');
		$q = trim((string)$this->input->get('q'));

		// Campus scope lives inside the LEFT JOIN so zero-stock items still surface.
		$campus_sql = '';
		if ($campus_id > 0) {
			$this->_assert_campus_access($campus_id);
			$campus_sql = ' AND p.campus_id = ' . $campus_id;
		} elseif (!$this->_is_admin()) {
			$allowed = $this->_inventory_campus_ids();
			if (!count($allowed)) {
				$this->_json(array(
					'success' => true,
					'data' => array(),
					'count' => 0,
					'out_of_stock_count' => 0,
					'campus_id' => $campus_id ? $campus_id : null,
				));
			}
			$campus_sql = ' AND p.campus_id IN (' . implode(',', array_map('intval', $allowed)) . ')';
		}

		$where_q = '';
		$binds = array();
		if ($q !== '') {
			$where_q = ' AND pn.product_name LIKE ?';
			$binds[] = '%' . $q . '%';
		}

		$sql = "SELECT
				pn.product_name_id,
				pn.product_name,
				CAST(pn.low_stock_alert_qty AS UNSIGNED) AS alert_quantity,
				COUNT(p.product_id) AS stock,
				SUM(CASE WHEN p.saleable = 1 THEN 1 ELSE 0 END) AS saleable_count,
				SUM(CASE WHEN p.consumeable = 1 THEN 1 ELSE 0 END) AS consumable_count,
				MAX(NULLIF(p.product_image, '')) AS product_image
			FROM product_names pn
			LEFT JOIN products p
				ON p.product_name_id = pn.product_name_id
				AND p.sold = 0
				AND p.consume = 0
				AND p.status = 1
				{$campus_sql}
			WHERE pn.low_stock_alert_qty > 0
				{$where_q}
			GROUP BY pn.product_name_id, pn.product_name, pn.low_stock_alert_qty
			HAVING COUNT(p.product_id) <= CAST(pn.low_stock_alert_qty AS UNSIGNED)
			ORDER BY COUNT(p.product_id) ASC, pn.product_name ASC
			LIMIT 500";
		$rows = count($binds)
			? $this->db->query($sql, $binds)->result_array()
			: $this->db->query($sql)->result_array();

		$out_of_stock = 0;
		foreach ($rows as &$row) {
			$row['product_name_id'] = (int)$row['product_name_id'];
			$row['stock'] = (int)$row['stock'];
			$row['alert_quantity'] = (int)$row['alert_quantity'];
			$row['saleable_count'] = (int)$row['saleable_count'];
			$row['consumable_count'] = (int)$row['consumable_count'];
			$row['shortage'] = max(0, $row['alert_quantity'] - $row['stock']);
			$row['severity'] = $row['stock'] <= 0 ? 'out' : 'low';
			if ($row['stock'] <= 0) $out_of_stock++;
			$row['image_url'] = $this->_img_url(isset($row['product_image']) ? $row['product_image'] : '');
		}
		unset($row);

		$this->_json(array(
			'success' => true,
			'data' => $rows,
			'count' => count($rows),
			'out_of_stock_count' => $out_of_stock,
			'campus_id' => $campus_id ? $campus_id : null,
		));
	}

	public function names()
	{
		// Full catalogue for tree UI (legacy add_product_name). Optional q filters by name.
		$q = trim((string)$this->input->get('q'));
		$lightweight = (int)$this->input->get('lightweight') === 1;
		if ($lightweight) {
			// Purchase-request forms only need the catalogue hierarchy. Avoid the
			// expensive per-name stock subquery and schema check on this hot path.
			$this->db->select('product_names.product_name_id, product_names.product_name, product_names.sub_of');
		} else {
			$this->_ensure_low_stock_alert_column();
			// Aggregate stock once and join it to the catalogue. The old correlated
			// subquery scanned products again for every product-name row.
			$this->db->select('product_names.*, COALESCE(stock.stock_count, 0) AS stock_count', false);
		}
		$this->db->from('product_names');
		if (!$lightweight) {
			$this->db->join(
				'(SELECT product_name_id, COUNT(*) AS stock_count
				  FROM products
				  WHERE consume = 0 AND sold = 0
				  GROUP BY product_name_id) stock',
				'stock.product_name_id = product_names.product_name_id',
				'left',
				false
			);
		}
		if ($q !== '') $this->db->like('product_name', $q);
		$this->db->order_by('product_names.product_name', 'ASC');
		$this->db->limit(5000);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function save_name()
	{
		$body = $this->_body();
		$id = (int)(isset($body['product_name_id']) ? $body['product_name_id'] : 0);
		$name = isset($body['product_name']) ? trim($body['product_name']) : '';
		if ($name === '') $this->_json(array('success' => false, 'message' => 'Name required'), 422);

		$sub_of = null;
		if (isset($body['sub_of']) && $body['sub_of'] !== '' && $body['sub_of'] !== null) {
			$sub_of = (int)$body['sub_of'];
			if ($sub_of <= 0) $sub_of = null;
		}
		$type = isset($body['type']) ? (int)$body['type'] : null; // 0 Inventory, 1 Asset
		$low_stock_alert_qty = isset($body['low_stock_alert_qty'])
			? max(0, (int)$body['low_stock_alert_qty'])
			: null;
		$unit_of_measure = null;
		if (isset($body['unit_of_measure'])) {
			$unit_of_measure = trim((string)$body['unit_of_measure']);
			if ($unit_of_measure === '') $unit_of_measure = 'Piece';
			$unit_of_measure = substr($unit_of_measure, 0, 40);
		}

		$data = array('product_name' => $name);
		if ($sub_of !== null) $data['sub_of'] = $sub_of;
		elseif (array_key_exists('sub_of', $body) && ($body['sub_of'] === null || $body['sub_of'] === '')) {
			$data['sub_of'] = null;
		}
		if ($type !== null && ($type === 0 || $type === 1)) {
			$data['type'] = $type;
		}
		$this->_ensure_low_stock_alert_column();
		if ($unit_of_measure !== null) $data['unit_of_measure'] = $unit_of_measure;
		if ($low_stock_alert_qty !== null) {
			$data['low_stock_alert_qty'] = $low_stock_alert_qty;
		}

		if ($id > 0) {
			// Don't re-parent under itself
			if ($sub_of !== null && $sub_of === $id) {
				$this->_json(array('success' => false, 'message' => 'Cannot set product as its own parent'), 422);
			}
			$this->db->where('product_name_id', $id)->update('product_names', $data);
		} else {
			if (!isset($data['has_sub']) && $this->db->field_exists('has_sub', 'product_names')) {
				$data['has_sub'] = 0;
			}
			if (!isset($data['type'])) $data['type'] = 0;
			$this->db->insert('product_names', $data);
			$id = (int)$this->db->insert_id();
		}

		// Legacy: parent gets has_sub=1 when a child is attached
		if ($sub_of && $this->db->field_exists('has_sub', 'product_names')) {
			$this->db->where('product_name_id', $sub_of)->update('product_names', array('has_sub' => 1));
		}

		$this->_json(array('success' => true, 'product_name_id' => $id));
	}

	public function delete_name($id = 0)
	{
		$id = (int)$id;
		if (!$id) $this->_json(array('success' => false, 'message' => 'Invalid id'), 422);
		$used = $this->db->where('product_name_id', $id)->count_all_results('products');
		if ($used > 0) $this->_json(array('success' => false, 'message' => 'Name is used by stock units'), 409);
		$kids = $this->db->where('sub_of', $id)->count_all_results('product_names');
		if ($kids > 0) {
			$this->_json(array('success' => false, 'message' => 'Delete sub-products first'), 409);
		}
		$this->db->where('product_name_id', $id)->delete('product_names');
		$this->_json(array('success' => true));
	}

	// ─── Rooms / Subrooms ───────────────────────────────────

	public function rooms()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('rooms.*, campuses.campus_name');
		$this->db->from('rooms');
		$this->db->join('campuses', 'campuses.campus_id = rooms.campus_id', 'left');
		$this->_apply_campus_filter('rooms.campus_id', $campus_id);
		$this->db->order_by('rooms.room_name', 'ASC');
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function save_room()
	{
		$body = $this->_body();
		$id = (int)(isset($body['room_id']) ? $body['room_id'] : 0);
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$name = isset($body['room_name']) ? trim($body['room_name']) : '';
		if (!$campus_id || $name === '') $this->_json(array('success' => false, 'message' => 'campus_id and room_name required'), 422);
		$this->_assert_campus_access($campus_id);
		$data = array('campus_id' => $campus_id, 'room_name' => $name);
		if ($id > 0) {
			$this->db->where('room_id', $id)->update('rooms', $data);
		} else {
			$this->db->insert('rooms', $data);
			$id = $this->db->insert_id();
		}
		$this->_json(array('success' => true, 'room_id' => $id));
	}

	public function delete_room($id = 0)
	{
		$id = (int)$id;
		$this->db->where('room_id', $id)->delete('rooms');
		$this->_json(array('success' => true));
	}

	public function subrooms()
	{
		$room_id = (int)$this->input->get('room_id');
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('subrooms.*, rooms.room_name, rooms.campus_id');
		$this->db->from('subrooms');
		$this->db->join('rooms', 'rooms.room_id = subrooms.room_id', 'left');
		if ($room_id > 0) $this->db->where('subrooms.room_id', $room_id);
		$this->_apply_campus_filter('rooms.campus_id', $campus_id);
		$this->db->order_by('subrooms.subroom_name', 'ASC');
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function save_subroom()
	{
		$body = $this->_body();
		$id = (int)(isset($body['subroom_id']) ? $body['subroom_id'] : 0);
		$room_id = (int)(isset($body['room_id']) ? $body['room_id'] : 0);
		$name = isset($body['subroom_name']) ? trim($body['subroom_name']) : '';
		if (!$room_id || $name === '') $this->_json(array('success' => false, 'message' => 'room_id and subroom_name required'), 422);
		$data = array('room_id' => $room_id, 'subroom_name' => $name);
		if ($id > 0) {
			$this->db->where('subroom_id', $id)->update('subrooms', $data);
		} else {
			$this->db->insert('subrooms', $data);
			$id = $this->db->insert_id();
		}
		$this->_json(array('success' => true, 'subroom_id' => $id));
	}

	public function delete_subroom($id = 0)
	{
		$this->db->where('subroom_id', (int)$id)->delete('subrooms');
		$this->_json(array('success' => true));
	}

	// ─── Vendors ────────────────────────────────────────────

	public function vendors()
	{
		$q = trim((string)$this->input->get('q'));
		$campus_id = (int)$this->input->get('campus_id');
		$status = strtolower(trim((string)$this->input->get('status')));
		// Real columns: name, shop_name, phone, address, image, campus_id, product_name_ids, status
		$this->db->select('vendors.*, vendors.name AS vendor_name, vendors.shop_name AS company_name, campuses.campus_name', false);
		$this->db->from('vendors');
		$this->db->join('campuses', 'campuses.campus_id = vendors.campus_id', 'left');
		if ($q !== '') {
			$this->db->group_start();
			$this->db->like('vendors.name', $q);
			$this->db->or_like('vendors.shop_name', $q);
			$this->db->or_like('vendors.phone', $q);
			$this->db->group_end();
		}
		if ($campus_id > 0) $this->db->where('vendors.campus_id', $campus_id);
		if ($status === 'active') {
			$this->db->group_start();
			$this->db->where('vendors.status', 'active');
			$this->db->or_where('vendors.status', '1');
			$this->db->or_where('vendors.status', 1);
			$this->db->group_end();
		} elseif ($status === 'inactive') {
			$this->db->group_start();
			$this->db->where('vendors.status', 'inactive');
			$this->db->or_where('vendors.status', '0');
			$this->db->or_where('vendors.status', 0);
			$this->db->group_end();
		}
		// status=all or empty → no status filter
		$this->db->order_by('vendors.name', 'ASC');
		$rows = $this->db->get()->result_array();
		foreach ($rows as &$row) {
			if (empty($row['vendor_name']) && !empty($row['name'])) $row['vendor_name'] = $row['name'];
			if (empty($row['company_name']) && !empty($row['shop_name'])) $row['company_name'] = $row['shop_name'];
			$row['image_url'] = $this->_img_url(isset($row['image']) ? $row['image'] : '');
			// Normalize status for SPA
			$st = isset($row['status']) ? strtolower(trim((string)$row['status'])) : 'active';
			$row['status'] = ($st === 'inactive' || $st === '0') ? 'inactive' : 'active';
			$ids = array();
			if (!empty($row['product_name_ids'])) {
				foreach (explode(',', $row['product_name_ids']) as $pid) {
					$pid = (int)trim($pid);
					if ($pid > 0) $ids[] = $pid;
				}
			}
			$row['product_name_id_list'] = $ids;
		}
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function save_vendor()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : 0);
		$name = isset($body['vendor_name']) ? trim($body['vendor_name']) : (isset($body['name']) ? trim($body['name']) : '');
		$shop = isset($body['company_name']) ? trim((string)$body['company_name']) : (isset($body['shop_name']) ? trim((string)$body['shop_name']) : '');
		$phone = isset($body['phone']) ? trim((string)$body['phone']) : '';
		$address = isset($body['address']) ? trim((string)$body['address']) : '';
		$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
		$status = isset($body['status']) ? trim((string)$body['status']) : 'active';
		if ($status !== 'inactive') $status = 'active';

		$product_ids = array();
		if (isset($body['product_name_ids'])) {
			$raw = $body['product_name_ids'];
			if (is_array($raw)) {
				foreach ($raw as $pid) {
					$pid = (int)$pid;
					if ($pid > 0) $product_ids[] = $pid;
				}
			} else {
				foreach (explode(',', (string)$raw) as $pid) {
					$pid = (int)trim($pid);
					if ($pid > 0) $product_ids[] = $pid;
				}
			}
		}

		// Legacy required fields (inventory/add_vendor)
		if ($campus_id <= 0) $this->_json(array('success' => false, 'message' => 'Campus is required'), 422);
		if (!count($product_ids)) $this->_json(array('success' => false, 'message' => 'Select at least one vendor product'), 422);
		if ($name === '') $this->_json(array('success' => false, 'message' => 'Vendor name is required'), 422);
		if ($shop === '') $this->_json(array('success' => false, 'message' => 'Shop name is required'), 422);
		if ($phone === '') $this->_json(array('success' => false, 'message' => 'Phone is required'), 422);
		if ($address === '') $this->_json(array('success' => false, 'message' => 'Address is required'), 422);

		$this->_assert_campus_access($campus_id);

		$data = array(
			'name' => $name,
			'shop_name' => $shop,
			'phone' => $phone,
			'address' => $address,
			'campus_id' => $campus_id,
			'status' => $status,
			'product_name_ids' => implode(',', $product_ids),
		);
		if (isset($body['image'])) $data['image'] = trim((string)$body['image']);

		if ($id > 0) {
			$this->db->where('id', $id)->update('vendors', $data);
		} else {
			if (!isset($data['image'])) $data['image'] = '';
			$data['created_by'] = $this->current_user['user_id'];
			$data['created_at'] = date('Y-m-d H:i:s');
			$this->db->insert('vendors', $data);
			$id = $this->db->insert_id();
		}
		$this->_json(array('success' => true, 'id' => $id));
	}

	public function delete_vendor($id = 0)
	{
		$this->db->where('id', (int)$id)->delete('vendors');
		$this->_json(array('success' => true));
	}

	// ─── Purchase requests ──────────────────────────────────

	public function purchase_requests()
	{
		$from = $this->input->get('from_date');
		$to = $this->input->get('to_date');
		$final = $this->input->get('final');
		$campus_id = (int)$this->input->get('campus_id');
		$project_id = (int)$this->input->get('project_id');

		$this->_ensure_journey_audit_columns();
		$select = 'purchase_requests.*, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name, vendors.name AS vendor_name, vendors.shop_name AS vendor_shop, purchase_requests.purchase_from AS vendor_id';
		if ($this->db->table_exists('construction_projects') && $this->db->field_exists('project_id', 'purchase_requests')) {
			$select .= ', construction_projects.project_name';
		}
		$this->db->select($select, false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = purchase_requests.subroom_id', 'left');
		$this->db->join('vendors', 'vendors.id = purchase_requests.purchase_from', 'left');
		if ($this->db->table_exists('construction_projects') && $this->db->field_exists('project_id', 'purchase_requests')) {
			$this->db->join('construction_projects', 'construction_projects.id = purchase_requests.project_id', 'left');
		}
		if ($from) $this->db->where('purchase_requests.created_at >=', $from . ' 00:00:00');
		if ($to) $this->db->where('purchase_requests.created_at <=', $to . ' 23:59:59');
		if ($final === '0' || $final === '1') {
			$this->db->where('purchase_requests.final', (int)$final);
		}
		$filter_by_project = false;
		if ($project_id > 0 && $this->db->field_exists('project_id', 'purchase_requests')) {
			$this->_assert_construction_project_access($project_id);
			$this->db->where('purchase_requests.project_id', $project_id);
			$filter_by_project = true;
		}
		$has_project = trim((string)$this->input->get('has_project'));
		if ($has_project === '1' && $this->db->field_exists('project_id', 'purchase_requests')) {
			$this->db->where('purchase_requests.project_id IS NOT NULL', null, false);
			$this->db->where('purchase_requests.project_id >', 0);
		}
		if (!$filter_by_project) {
			$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		}
		$this->db->order_by('purchase_requests.purchase_request_id', 'DESC');
		$this->db->limit(500);
		$rows = $this->db->get()->result_array();

		// Payment rollups let project purchase screens show vendor-wise paid and
		// remaining figures without loading every PR journey separately.
		$vendor_payments = array();
		if (count($rows) && $this->db->table_exists('payment_aggrements')) {
			$purchase_nos = array();
			foreach ($rows as $row) {
				if (!empty($row['purchase_no'])) $purchase_nos[$row['purchase_no']] = true;
			}
			if (count($purchase_nos)) {
				$this->db->select('purchase_no, vendor_id, SUM(amount) AS agreed_amount, SUM(CASE WHEN paid = 1 THEN amount ELSE 0 END) AS given_amount', false);
				$this->db->from('payment_aggrements');
				$this->db->where_in('purchase_no', array_keys($purchase_nos));
				$this->db->group_by(array('purchase_no', 'vendor_id'));
				$vendor_payments = $this->db->get()->result_array();
			}
		}

		$this->_json(array('success' => true, 'data' => $rows, 'vendor_payments' => $vendor_payments));
	}

	public function create_purchase_request()
	{
		$body = $this->_body();
		$lines = isset($body['lines']) && is_array($body['lines']) ? $body['lines'] : array();
		$title = isset($body['title']) ? trim($body['title']) : 'Purchase Request';
		if (!count($lines)) $this->_json(array('success' => false, 'message' => 'Add at least one line'), 422);

		$this->_ensure_journey_audit_columns();
		$purchase_no = $this->_purchase_no();
		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		// Optional construction project (header or per-line)
		$header_project_id = isset($body['project_id']) ? (int)$body['project_id'] : 0;
		if ($header_project_id > 0) {
			$this->_assert_construction_project_access($header_project_id);
		}
		foreach ($lines as $line) {
			$campus_id = (int)$line['campus_id'];
			$this->_assert_campus_access($campus_id, true);
			$row = array(
				'title' => $title,
				'purchase_no' => $purchase_no,
				'campus_id' => $campus_id,
				'room_id' => isset($line['room_id']) ? (int)$line['room_id'] : 0,
				'subroom_id' => isset($line['subroom_id']) ? (int)$line['subroom_id'] : 0,
				'product_name_id' => (int)$line['product_name_id'],
				'product_quantity' => max(1, (int)$line['quantity']),
				'add_by' => $name,
				'purchased_by' => $this->current_user['user_id'],
				'status' => 0,
				'final' => 0,
				'purchased' => 0,
				'gate_approval' => 0,
				'approval' => 0,
			);
			if ($this->db->field_exists('gate_received_qty', 'purchase_requests')) {
				$row['gate_received_qty'] = 0;
			}
			$project_id = isset($line['project_id']) ? (int)$line['project_id'] : $header_project_id;
			if ($project_id > 0 && $this->db->field_exists('project_id', 'purchase_requests')) {
				$row['project_id'] = $project_id;
			}
			$this->db->insert('purchase_requests', $row);
		}
		$this->_json(array('success' => true, 'purchase_no' => $purchase_no));
	}

	public function update_purchase_request_status()
	{
		$body = $this->_body();
		$ids = isset($body['purchase_request_ids']) && is_array($body['purchase_request_ids']) ? $body['purchase_request_ids'] : array();
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		// 0 = pending, 1 = approved, 2 = rejected (legacy Inventory)
		$status = isset($body['status']) ? (int)$body['status'] : 1;
		if (!in_array($status, array(0, 1, 2), true)) {
			$this->_json(array('success' => false, 'message' => 'Invalid status'), 422);
		}
		if (!count($ids) && $purchase_no === '') {
			$this->_json(array('success' => false, 'message' => 'ids or purchase_no required'), 422);
		}
		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		if ($name === '') $name = 'POS';
		$now = date('Y-m-d H:i:s');
		$update = array('status' => $status);
		// Legacy columns: approve_by + approved_at (set on approve or reject)
		if ($status === 1 || $status === 2) {
			if ($this->db->field_exists('approve_by', 'purchase_requests')) {
				$update['approve_by'] = $name;
			}
			if ($this->db->field_exists('approved_at', 'purchase_requests')) {
				$update['approved_at'] = $now;
			}
		}
		if (count($ids)) {
			$this->db->where_in('purchase_request_id', array_map('intval', $ids));
		} else {
			$this->db->where('purchase_no', $purchase_no);
		}
		// Only pending / not-yet-final lines can be approved or rejected
		$this->db->where('final', 0);
		$this->db->update('purchase_requests', $update);
		$this->_json(array(
			'success' => true,
			'updated' => $this->db->affected_rows(),
			'status' => $status,
			'approve_by' => isset($update['approve_by']) ? $update['approve_by'] : null,
			'approved_at' => isset($update['approved_at']) ? $update['approved_at'] : null,
			'message' => $status === 2 ? 'Purchase request rejected' : ($status === 1 ? 'Purchase request approved' : 'Status updated'),
		));
	}

	/**
	 * Cancel a PR at any journey step, only if:
	 * - no GRN yet (no line with approval=1)
	 * - no installment paid/waived yet
	 */
	public function cancel_purchase_request()
	{
		$body = $this->_body();
		$purchase_no = isset($body['purchase_no']) ? trim((string)$body['purchase_no']) : '';
		if ($purchase_no === '') {
			$this->_json(array('success' => false, 'message' => 'purchase_no required'), 422);
		}

		$this->_ensure_journey_audit_columns();

		$lines = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no))->result_array();
		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Purchase request not found'), 404);
		}

		$all_rejected = true;
		$has_grn = false;
		foreach ($lines as $line) {
			if ((int)$line['status'] !== 2) $all_rejected = false;
			if ((int)$line['approval'] === 1) $has_grn = true;
		}
		if ($all_rejected) {
			$this->_json(array('success' => false, 'message' => 'Purchase request is already cancelled / rejected'), 409);
		}
		if ($has_grn) {
			$this->_json(array(
				'success' => false,
				'message' => 'Cannot cancel — GRN / stock entry already done for this purchase request',
			), 422);
		}

		$paid_count = 0;
		if ($this->db->table_exists('payment_aggrements')) {
			$paid_count = (int)$this->db
				->where('purchase_no', $purchase_no)
				->where('paid', 1)
				->count_all_results('payment_aggrements');
		}
		if ($paid_count > 0) {
			$this->_json(array(
				'success' => false,
				'message' => 'Cannot cancel — payment already made (or waived) on this purchase request',
			), 422);
		}

		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$update = array(
			'status' => 2,
			'purchased' => 0,
		);
		if ($this->db->field_exists('cancelled_by', 'purchase_requests')) {
			$update['cancelled_by'] = $name;
		}
		if ($this->db->field_exists('cancelled_at', 'purchase_requests')) {
			$update['cancelled_at'] = $now;
		}
		// If never approved, also stamp approve fields so lists show who stopped it
		if ($this->db->field_exists('approve_by', 'purchase_requests')) {
			$has_approver = false;
			foreach ($lines as $line) {
				if (!empty($line['approve_by']) && (int)$line['status'] === 1) {
					$has_approver = true;
					break;
				}
			}
			if (!$has_approver) {
				$update['approve_by'] = $name;
				if ($this->db->field_exists('approved_at', 'purchase_requests')) {
					$update['approved_at'] = $now;
				}
			}
		}

		$this->db->where('purchase_no', $purchase_no)->update('purchase_requests', $update);

		// Drop unpaid agreements so they leave Payments / dashboard queues
		$deleted_agreements = 0;
		if ($this->db->table_exists('payment_aggrements')) {
			$this->db->where('purchase_no', $purchase_no)->where('paid', 0)->delete('payment_aggrements');
			$deleted_agreements = $this->db->affected_rows();
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Purchase request cancelled',
			'cancelled_by' => $name,
			'cancelled_at' => $now,
			'deleted_agreements' => $deleted_agreements,
		));
	}

	public function delete_purchase_request($id = 0)
	{
		$this->db->where('purchase_request_id', (int)$id)->delete('purchase_requests');
		$this->_json(array('success' => true));
	}

	/**
	 * Full PR journey: lines + quotes + payments + computed step states.
	 * GET purchase_journey?purchase_no=PR-1
	 */
	public function purchase_journey()
	{
		$purchase_no = trim((string)$this->input->get('purchase_no'));
		if ($purchase_no === '') {
			$this->_json(array('success' => false, 'message' => 'purchase_no required'), 422);
		}

		$this->_ensure_quote_meta_columns();
		$this->_ensure_journey_audit_columns();

		$this->db->select('purchase_requests.*, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name, vendors.name AS vendor_name, vendors.shop_name AS vendor_shop, vendors.phone AS vendor_phone, vendors.address AS vendor_address', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = purchase_requests.subroom_id', 'left');
		$this->db->join('vendors', 'vendors.id = purchase_requests.purchase_from', 'left');
		$this->db->where('purchase_requests.purchase_no', $purchase_no);
		$this->_apply_campus_filter('purchase_requests.campus_id', 0, true);
		$this->db->order_by('purchase_requests.purchase_request_id', 'ASC');
		$lines = $this->db->get()->result_array();
		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Purchase request not found'), 404);
		}

		$this->db->select('purchase_request_prices.*, purchase_request_prices.purchase_request_price_id AS id, purchase_request_prices.approve AS approved, vendors.name AS vendor_name, vendors.shop_name AS company_name, product_names.product_name, purchase_requests.product_quantity, purchase_requests.campus_id', false);
		$this->db->from('purchase_request_prices');
		$this->db->join('vendors', 'vendors.id = purchase_request_prices.vendor_id', 'left');
		$this->db->join('purchase_requests', 'purchase_requests.purchase_request_id = purchase_request_prices.purchase_request_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->where('purchase_requests.purchase_no', $purchase_no);
		$this->db->order_by('purchase_request_prices.vendor_id', 'ASC');
		$quotes = $this->db->get()->result_array();
		foreach ($quotes as &$quote) {
			$quote['quote_file_url'] = $this->_img_url(isset($quote['quote_file']) ? $quote['quote_file'] : '');
		}
		unset($quote);

		$payments = array();
		if ($this->db->table_exists('payment_aggrements')) {
			$payments = $this->db->get_where('payment_aggrements', array('purchase_no' => $purchase_no))->result_array();
			foreach ($payments as &$payment) {
				$payment['image_url'] = $this->_img_url(isset($payment['image']) ? $payment['image'] : '');
			}
			unset($payment);
		}

		$all_approved = true;
		$all_rejected = count($lines) > 0;
		$all_vendor = true;
		$all_final = true;
		$all_purchased = true;
		$all_gate = true;
		$all_grn = true;
		$has_any_grn = false;
		$cancelled_by = '';
		$cancelled_at = '';
		foreach ($lines as $line) {
			$st = (int)$line['status'];
			if ($st !== 1) $all_approved = false;
			if ($st !== 2) $all_rejected = false;
			if (empty($line['purchase_from'])) $all_vendor = false;
			if ((int)$line['final'] !== 1) $all_final = false;
			if ((int)$line['purchased'] !== 1) $all_purchased = false;
			if ((int)$line['gate_approval'] !== 1) $all_gate = false;
			if ((int)$line['approval'] !== 1) $all_grn = false;
			if ((int)$line['approval'] === 1) $has_any_grn = true;
			if ($cancelled_by === '' && !empty($line['cancelled_by'])) {
				$cancelled_by = $line['cancelled_by'];
			}
			if ($cancelled_at === '' && !empty($line['cancelled_at'])) {
				$cancelled_at = $line['cancelled_at'];
			}
		}
		$has_quotes = count($quotes) > 0;

		// Group lines by selected vendor for multi-supplier payments
		$vendor_groups_map = array();
		foreach ($lines as $line) {
			$vid = !empty($line['purchase_from']) ? (int)$line['purchase_from'] : 0;
			if ($vid <= 0) continue;
			if (!isset($vendor_groups_map[$vid])) {
				$vendor_groups_map[$vid] = array(
					'vendor_id' => $vid,
					'vendor_name' => isset($line['vendor_name']) ? $line['vendor_name'] : '',
					'shop_name' => isset($line['vendor_shop']) ? $line['vendor_shop'] : '',
					'phone' => isset($line['vendor_phone']) ? $line['vendor_phone'] : '',
					'address' => isset($line['vendor_address']) ? $line['vendor_address'] : '',
					'total' => 0,
					'line_count' => 0,
					'lines' => array(),
					'payments' => array(),
					'has_agreement' => false,
					'purchased' => true,
				);
			}
			$line_total = (float)$line['product_quantity'] * (float)$line['purchase_price'];
			$vendor_groups_map[$vid]['total'] += $line_total;
			$vendor_groups_map[$vid]['line_count']++;
			$vendor_groups_map[$vid]['lines'][] = array(
				'purchase_request_id' => (int)$line['purchase_request_id'],
				'product_name' => isset($line['product_name']) ? $line['product_name'] : '',
				'product_quantity' => $line['product_quantity'],
				'purchase_price' => $line['purchase_price'],
				'line_total' => $line_total,
			);
			if ((int)$line['purchased'] !== 1) {
				$vendor_groups_map[$vid]['purchased'] = false;
			}
		}
		foreach ($payments as $p) {
			$vid = isset($p['vendor_id']) ? (int)$p['vendor_id'] : 0;
			if ($vid <= 0) continue;
			if (!isset($vendor_groups_map[$vid])) {
				$vrow = $this->db->get_where('vendors', array('id' => $vid))->row_array();
				$vendor_groups_map[$vid] = array(
					'vendor_id' => $vid,
					'vendor_name' => $vrow && isset($vrow['name']) ? $vrow['name'] : '',
					'shop_name' => $vrow && isset($vrow['shop_name']) ? $vrow['shop_name'] : '',
					'phone' => $vrow && isset($vrow['phone']) ? $vrow['phone'] : '',
					'address' => $vrow && isset($vrow['address']) ? $vrow['address'] : '',
					'total' => 0,
					'line_count' => 0,
					'lines' => array(),
					'payments' => array(),
					'has_agreement' => false,
					'purchased' => false,
				);
			}
			$vendor_groups_map[$vid]['payments'][] = $p;
			$vendor_groups_map[$vid]['has_agreement'] = true;
		}
		foreach ($vendor_groups_map as &$vg) {
			$agreed = 0;
			foreach ($vg['payments'] as $p) {
				$agreed += (float)$p['amount'];
			}
			$total = (float)$vg['total'];
			$remaining = round($total - $agreed, 2);
			if ($remaining < 0) $remaining = 0;
			$vg['agreed_amount'] = round($agreed, 2);
			$vg['remaining_amount'] = $remaining;
			// Full when owed total is covered (or no price and at least one installment exists)
			$vg['agreement_full'] = $total > 0
				? ($agreed + 0.009 >= $total)
				: !empty($vg['has_agreement']);
		}
		unset($vg);
		$vendor_groups = array_values($vendor_groups_map);
		$vendors_with_lines = 0;
		$vendors_with_agreement = 0;
		$vendors_agreement_full = 0;
		foreach ($vendor_groups as $g) {
			if ($g['line_count'] > 0) {
				$vendors_with_lines++;
				if ($g['has_agreement']) $vendors_with_agreement++;
				if (!empty($g['agreement_full'])) $vendors_agreement_full++;
			}
		}
		// Agreement done when every selected vendor's installments cover their owed total
		$agreement_done = $all_final
			&& $all_vendor
			&& $vendors_with_lines > 0
			&& $vendors_agreement_full >= $vendors_with_lines;

		$payments_total = count($payments);
		$payments_unpaid = 0;
		$payments_paid = 0;
		foreach ($payments as $p) {
			if (!empty($p['paid'])) $payments_paid++;
			else $payments_unpaid++;
		}
		// Cancel allowed until any GRN or any paid/waived installment
		$cancellable = !$all_rejected && !$has_any_grn && $payments_paid === 0;
		$cancel_blocked_reason = '';
		if ($all_rejected) {
			$cancel_blocked_reason = 'Already cancelled / rejected';
		} elseif ($has_any_grn) {
			$cancel_blocked_reason = 'GRN / stock entry already done';
		} elseif ($payments_paid > 0) {
			$cancel_blocked_reason = 'Payment already made (or waived)';
		}

		// Settled only when agreement exists and every installment is paid/waived
		$all_payments_settled = $agreement_done && $payments_total > 0 && $payments_unpaid === 0;
		$payments_pending = $agreement_done && $payments_unpaid > 0;

		$payment_done_label = 'Finalise & Payment Agreement';
		$payment_hint = 'Finalise quotation then create payment installments per supplier';
		if ($all_payments_settled) {
			$payment_done_label = 'Payments Complete';
			$payment_hint = 'All installments paid or waived';
		} elseif ($payments_pending) {
			$payment_done_label = 'Payments Pending (' . $payments_unpaid . ')';
			$payment_hint = $payments_unpaid . ' installment(s) still unpaid — mark paid when cash goes out';
		} elseif ($agreement_done) {
			$payment_done_label = 'Payment Agreements Added';
			$payment_hint = 'Agreements saved for all suppliers — add/pay installments';
		} elseif ($all_final && $vendors_with_lines > 0) {
			$payment_done_label = 'Payment Agreements (' . $vendors_with_agreement . '/' . $vendors_with_lines . ')';
			$payment_hint = 'Add payment installments for each supplier';
		}

		$defs = array(
			array(
				'id' => 'created',
				'pending_label' => 'Purchase Request',
				'done_label' => 'Purchase Request Added',
				'hint' => 'Request created with product lines',
				'done' => true,
			),
			array(
				'id' => 'approve',
				'pending_label' => 'Approve Purchase Request',
				'done_label' => $all_rejected
					? ($cancelled_by !== '' ? 'Purchase Request Cancelled' : 'Purchase Request Rejected')
					: 'Purchase Request Approved',
				'hint' => $all_rejected
					? ($cancelled_by !== ''
						? 'This purchase request was cancelled'
						: 'This purchase request was rejected')
					: 'Approve or reject this purchase request',
				'done' => $all_approved || $all_rejected,
			),
			array(
				'id' => 'quote_add',
				'pending_label' => 'Add Quotation',
				'done_label' => 'Quotations Added',
				'hint' => 'Add vendor prices (vendors may quote some or all items)',
				'done' => $has_quotes,
			),
			array(
				'id' => 'quote_select',
				'pending_label' => 'Select Quotation',
				'done_label' => 'Vendors Selected',
				'hint' => 'Pick a vendor quotation for each item',
				'done' => $all_vendor,
			),
			array(
				'id' => 'payment',
				'pending_label' => 'Finalise & Payment Agreement',
				'done_label' => $payment_done_label,
				'hint' => $payment_hint,
				// Agreement unlocks gate/GRN; unpaid installments keep payment step in "attention"
				'done' => $agreement_done,
				'attention' => $payments_pending ? true : false,
			),
			array(
				'id' => 'gate',
				'pending_label' => 'Gate Approval',
				'done_label' => 'Gate Approved',
				'hint' => 'Security selects which items arrived (partial qty OK over multiple days)',
				'done' => $all_gate,
			),
			array(
				'id' => 'grn',
				'pending_label' => 'GRN / Enter Stock',
				'done_label' => 'In Inventory',
				'hint' => 'Enter stock into campus / room / subroom',
				'done' => $all_grn,
			),
		);

		$steps = array();
		$current = null;
		$found_current = false;
		foreach ($defs as $def) {
			$state = 'upcoming';
			$attention = !empty($def['attention']);
			if ($all_rejected && $def['id'] !== 'created' && $def['id'] !== 'approve') {
				// Rejected PR stops the journey — later steps stay locked.
				$state = 'upcoming';
			} elseif ($def['done']) {
				// Agreement done but installments unpaid → attention (not green "all good")
				$state = $attention ? 'attention' : 'done';
			} elseif (!$found_current) {
				$state = 'current';
				$current = $def['id'];
				$found_current = true;
			}
			$steps[] = array(
				'id' => $def['id'],
				'pending_label' => $def['pending_label'],
				'done_label' => $def['done_label'],
				'label' => ($def['done'] || $attention) ? $def['done_label'] : $def['pending_label'],
				'state' => $state,
				'hint' => $def['hint'],
				'attention' => $attention,
			);
		}
		if ($all_rejected) {
			$current = 'approve';
			$found_current = true;
		} elseif ($payments_pending && $all_grn) {
			// Stock done but cash still owed — keep focus on payments
			$current = 'payment';
			$found_current = true;
		} elseif (!$found_current) {
			$current = $all_payments_settled ? 'complete' : 'payment';
		}

		$title = isset($lines[0]['title']) ? $lines[0]['title'] : $purchase_no;
		$L = $lines[0];
		$pay_vendor = null;
		foreach ($lines as $line) {
			if (!empty($line['purchase_from'])) {
				$pay_vendor = array(
					'id' => (int)$line['purchase_from'],
					'vendor_name' => isset($line['vendor_name']) ? $line['vendor_name'] : '',
					'shop_name' => isset($line['vendor_shop']) ? $line['vendor_shop'] : '',
					'phone' => isset($line['vendor_phone']) ? $line['vendor_phone'] : '',
					'address' => isset($line['vendor_address']) ? $line['vendor_address'] : '',
				);
				break;
			}
		}
		// Fallback: payment agreement vendor
		if (!$pay_vendor && count($payments)) {
			$p0 = $payments[0];
			$vid = isset($p0['vendor_id']) ? (int)$p0['vendor_id'] : 0;
			if ($vid) {
				$vrow = $this->db->get_where('vendors', array('id' => $vid))->row_array();
				if ($vrow) {
					$pay_vendor = array(
						'id' => $vid,
						'vendor_name' => isset($vrow['name']) ? $vrow['name'] : '',
						'shop_name' => isset($vrow['shop_name']) ? $vrow['shop_name'] : '',
						'phone' => isset($vrow['phone']) ? $vrow['phone'] : '',
						'address' => isset($vrow['address']) ? $vrow['address'] : '',
					);
				}
			}
		}
		$gate_receives = array();
		$can_reverse_gate = $this->_is_admin()
			|| $this->_access_flag('grn_gate_approval')
			|| $this->_access_flag('grn_approval');
		if ($this->db->table_exists('purchase_gate_receives')) {
			$this->db->select('purchase_gate_receives.*, product_names.product_name', false);
			$this->db->from('purchase_gate_receives');
			$this->db->join('purchase_requests', 'purchase_requests.purchase_request_id = purchase_gate_receives.purchase_request_id', 'left');
			$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
			$this->db->where('purchase_gate_receives.purchase_no', $purchase_no);
			$this->db->order_by('purchase_gate_receives.received_at', 'DESC');
			$this->db->order_by('purchase_gate_receives.id', 'DESC');
			$gate_receives = $this->db->get()->result_array();
			foreach ($gate_receives as &$receive) {
				$receive['can_reverse'] = $can_reverse_gate
					&& empty($receive['reversed_at']);
				$files = !empty($receive['images_json']) ? json_decode($receive['images_json'], true) : array();
				if (!is_array($files)) $files = array();
				$receive['image_files'] = array_values($files);
				$receive['image_urls'] = array();
				foreach ($receive['image_files'] as $file) {
					$url = $this->_img_url($file);
					if ($url) $receive['image_urls'][] = $url;
				}
			}
			unset($receive);
		}

		// Enrich lines with remaining gate qty for UI
		foreach ($lines as &$line) {
			$ordered = (int)$line['product_quantity'];
			$got = isset($line['gate_received_qty']) ? (int)$line['gate_received_qty'] : 0;
			if ($got < 0) $got = 0;
			$waived = isset($line['gate_waived_qty']) ? (int)$line['gate_waived_qty'] : 0;
			if (!$waived && (int)$line['gate_approval'] === 1 && $got < $ordered) $got = $ordered;
			$line['gate_received_qty'] = $got;
			$line['gate_remaining_qty'] = max(0, $ordered - $got - $waived);
		}
		unset($line);

		$this->_json(array(
			'success' => true,
			'data' => array(
				'purchase_no' => $purchase_no,
				'title' => $title,
				'lines' => $lines,
				'quotes' => $quotes,
				'payments' => $payments,
				'vendor_groups' => $vendor_groups,
				'vendors_with_agreement' => $vendors_with_agreement,
				'vendors_with_lines' => $vendors_with_lines,
				'gate_receives' => $gate_receives,
				'can_reverse_gate_receives' => $can_reverse_gate,
				'can_waive_gate' => isset($L['gate_waived_qty']) && $this->_access_flag('purchase_orders'),
				'steps' => $steps,
				'current_step' => $current,
				// Fully complete only when stock entered AND all installments settled
				'complete' => ($all_grn && $all_payments_settled),
				'stock_complete' => $all_grn,
				'payments_pending' => $payments_unpaid,
				'payments_paid' => $payments_paid,
				'payments_total' => $payments_total,
				'all_payments_settled' => $all_payments_settled,
				'rejected' => $all_rejected,
				'cancelled' => $all_rejected && $cancelled_by !== '',
				'cancellable' => $cancellable,
				'cancel_blocked_reason' => $cancel_blocked_reason,
				'cancelled_by' => $cancelled_by,
				'cancelled_at' => $cancelled_at,
				'vendor' => $pay_vendor,
				'add_by' => isset($L['add_by']) ? $L['add_by'] : '',
				'created_at' => isset($L['created_at']) ? $L['created_at'] : '',
				'approve_by' => isset($L['approve_by']) ? $L['approve_by'] : '',
				'approved_at' => isset($L['approved_at']) ? $L['approved_at'] : '',
				'quote_select_by' => isset($L['quote_select_by']) ? $L['quote_select_by'] : '',
				'quote_select_at' => isset($L['quote_select_at']) ? $L['quote_select_at'] : '',
				'qoutation_approve_by' => isset($L['qoutation_approve_by']) ? $L['qoutation_approve_by'] : '',
				'final_approve_at' => isset($L['final_approve_at']) ? $L['final_approve_at'] : '',
				'payment_agree_by' => isset($L['payment_agree_by']) ? $L['payment_agree_by'] : '',
				'payment_agree_at' => isset($L['payment_agree_at']) ? $L['payment_agree_at'] : '',
				'gate_approve_by' => isset($L['gate_approve_by']) ? $L['gate_approve_by'] : '',
				'gate_approve_at' => isset($L['gate_approve_at']) ? $L['gate_approve_at'] : '',
				'grn_by' => isset($L['grn_by']) ? $L['grn_by'] : '',
				'grn_at' => isset($L['grn_at']) ? $L['grn_at'] : '',
			),
		));
	}

	// ─── Quotes ─────────────────────────────────────────────

	private function _ensure_quote_meta_columns()
	{
		if (!$this->db->field_exists('created_by', 'purchase_request_prices')) {
			$this->db->query("ALTER TABLE `purchase_request_prices` ADD `created_by` VARCHAR(255) NULL DEFAULT NULL");
		}
		if (!$this->db->field_exists('created_at', 'purchase_request_prices')) {
			$this->db->query("ALTER TABLE `purchase_request_prices` ADD `created_at` DATETIME NULL DEFAULT NULL");
		}
		if (!$this->db->field_exists('quote_file', 'purchase_request_prices')) {
			$this->db->query("ALTER TABLE `purchase_request_prices` ADD `quote_file` VARCHAR(500) NULL DEFAULT NULL");
		}
	}

	public function quotations()
	{
		$this->_ensure_quote_meta_columns();
		$purchase_no = trim((string)$this->input->get('purchase_no'));
		$campus_id = (int)$this->input->get('campus_id');
		// selected: '' = all, '1' = approved/selected quotes, '0' = not selected
		$selected = $this->input->get('selected');
		$q = trim((string)$this->input->get('q'));

		$this->db->select('purchase_request_prices.*, purchase_request_prices.purchase_request_price_id AS id, purchase_request_prices.approve AS approved, vendors.name AS vendor_name, vendors.shop_name AS company_name, product_names.product_name, purchase_requests.product_quantity, purchase_requests.campus_id, purchase_requests.purchase_no, purchase_requests.title, purchase_requests.final, purchase_requests.status, purchase_requests.purchase_from, campuses.campus_name', false);
		$this->db->from('purchase_request_prices');
		$this->db->join('vendors', 'vendors.id = purchase_request_prices.vendor_id', 'left');
		$this->db->join('purchase_requests', 'purchase_requests.purchase_request_id = purchase_request_prices.purchase_request_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		if ($purchase_no !== '') {
			$this->db->where('purchase_requests.purchase_no', $purchase_no);
		} else {
			$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		}
		if ($selected === '1' || $selected === '0') {
			$this->db->where('purchase_request_prices.approve', (int)$selected);
		}
		if ($q !== '') {
			$this->db->group_start();
			$this->db->like('purchase_requests.purchase_no', $q);
			$this->db->or_like('purchase_requests.title', $q);
			$this->db->or_like('vendors.name', $q);
			$this->db->or_like('vendors.shop_name', $q);
			$this->db->or_like('product_names.product_name', $q);
			$this->db->group_end();
		}
		$this->db->order_by('purchase_requests.purchase_no', 'DESC');
		$this->db->order_by('purchase_request_prices.vendor_id', 'ASC');
		$this->db->order_by('purchase_request_prices.purchase_request_price_id', 'ASC');
		$this->db->limit(2000);
		$rows = $this->db->get()->result_array();
		foreach ($rows as &$row) {
			$row['quote_file_url'] = $this->_img_url(isset($row['quote_file']) ? $row['quote_file'] : '');
		}
		unset($row);
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function save_quote()
	{
		$this->_ensure_quote_meta_columns();
		$body = $this->_body();
		$purchase_request_id = (int)(isset($body['purchase_request_id']) ? $body['purchase_request_id'] : 0);
		$vendor_id = (int)(isset($body['vendor_id']) ? $body['vendor_id'] : 0);
		$price = isset($body['price']) ? (float)$body['price'] : 0;
		$quote_file = isset($body['quote_file']) ? trim((string)$body['quote_file']) : '';
		if (!$purchase_request_id || !$vendor_id) {
			$this->_json(array('success' => false, 'message' => 'purchase_request_id and vendor_id required'), 422);
		}
		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		if ($name === '') $name = 'POS';
		$now = date('Y-m-d H:i:s');

		$exists = $this->db->get_where('purchase_request_prices', array(
			'purchase_request_id' => $purchase_request_id,
			'vendor_id' => $vendor_id,
		))->row_array();
		if ($exists) {
			$pk = (int)$exists['purchase_request_price_id'];
			$update = array('price' => $price, 'created_by' => $name, 'created_at' => $now);
			if ($quote_file !== '') $update['quote_file'] = $quote_file;
			$this->db->where('purchase_request_price_id', $pk)->update('purchase_request_prices', $update);
			$id = $pk;
		} else {
			$this->db->insert('purchase_request_prices', array(
				'purchase_request_id' => $purchase_request_id,
				'vendor_id' => $vendor_id,
				'price' => $price,
				'approve' => 0,
				'created_by' => $name,
				'created_at' => $now,
				'quote_file' => $quote_file,
			));
			$id = $this->db->insert_id();
		}
		$this->_json(array('success' => true, 'id' => $id, 'created_by' => $name, 'created_at' => $now));
	}

	public function approve_quote()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : (isset($body['purchase_request_price_id']) ? $body['purchase_request_price_id'] : 0));
		$purchase_request_id = (int)(isset($body['purchase_request_id']) ? $body['purchase_request_id'] : 0);
		$vendor_id = (int)(isset($body['vendor_id']) ? $body['vendor_id'] : 0);

		// Allow approve by purchase_request_id + vendor_id (no price row id)
		if (!$id && $purchase_request_id && $vendor_id) {
			$quote = $this->db->get_where('purchase_request_prices', array(
				'purchase_request_id' => $purchase_request_id,
				'vendor_id' => $vendor_id,
			))->row_array();
			if (!$quote) $this->_json(array('success' => false, 'message' => 'Quote not found for this vendor/item'), 404);
			$id = (int)$quote['purchase_request_price_id'];
		} else {
			if (!$id) $this->_json(array('success' => false, 'message' => 'id required'), 422);
			$quote = $this->db->get_where('purchase_request_prices', array('purchase_request_price_id' => $id))->row_array();
			if (!$quote) $this->_json(array('success' => false, 'message' => 'Quote not found'), 404);
		}
		if (!$purchase_request_id) $purchase_request_id = (int)$quote['purchase_request_id'];

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$this->db->where('purchase_request_id', $purchase_request_id)->update('purchase_request_prices', array('approve' => 0));
		$this->db->where('purchase_request_price_id', $id)->update('purchase_request_prices', array('approve' => 1));
		$pr_upd = array(
			'purchase_from' => $quote['vendor_id'],
			'purchase_price' => $quote['price'],
			'purchased' => 0,
			'quote_select_by' => $name,
			'quote_select_at' => $now,
		);
		$this->db->where('purchase_request_id', $purchase_request_id)->update('purchase_requests', $pr_upd);
		$this->_json(array('success' => true, 'quote_select_by' => $name, 'quote_select_at' => $now));
	}

	/**
	 * Batch per-line vendor selection.
	 * POST { purchase_no, selections: [{ purchase_request_id, vendor_id }] }
	 */
	public function approve_line_quotations()
	{
		$body = $this->_body();
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		$selections = isset($body['selections']) && is_array($body['selections']) ? $body['selections'] : array();
		if ($purchase_no === '' || !count($selections)) {
			$this->_json(array('success' => false, 'message' => 'purchase_no and selections required'), 422);
		}

		$lines = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no))->result_array();
		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Purchase request not found'), 404);
		}
		$line_ids = array();
		foreach ($lines as $line) {
			$line_ids[(int)$line['purchase_request_id']] = true;
		}

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$selected = 0;

		foreach ($selections as $sel) {
			$pr_id = (int)(isset($sel['purchase_request_id']) ? $sel['purchase_request_id'] : 0);
			$vendor_id = (int)(isset($sel['vendor_id']) ? $sel['vendor_id'] : 0);
			if (!$pr_id || !$vendor_id) continue;
			if (empty($line_ids[$pr_id])) {
				$this->_json(array('success' => false, 'message' => 'Line does not belong to this purchase request'), 422);
			}
			$quote = $this->db->get_where('purchase_request_prices', array(
				'purchase_request_id' => $pr_id,
				'vendor_id' => $vendor_id,
			))->row_array();
			if (!$quote) {
				$this->_json(array(
					'success' => false,
					'message' => 'No quotation from this vendor for purchase_request_id ' . $pr_id,
				), 422);
			}
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_request_prices', array('approve' => 0));
			$this->db->where('purchase_request_price_id', $quote['purchase_request_price_id'])
				->update('purchase_request_prices', array('approve' => 1));
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_requests', array(
				'purchase_from' => $vendor_id,
				'purchase_price' => $quote['price'],
				'purchased' => 0,
				'quote_select_by' => $name,
				'quote_select_at' => $now,
			));
			$selected++;
		}

		if (!$selected) {
			$this->_json(array('success' => false, 'message' => 'No valid selections'), 422);
		}
		$this->_json(array(
			'success' => true,
			'message' => 'Line quotations selected',
			'selected_lines' => $selected,
			'quote_select_by' => $name,
			'quote_select_at' => $now,
		));
	}

	/**
	 * Select this vendor for every line they quoted (partial OK — skips unquoted lines).
	 * POST { purchase_no, vendor_id }
	 */
	public function approve_vendor_quotation()
	{
		$body = $this->_body();
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		$vendor_id = (int)(isset($body['vendor_id']) ? $body['vendor_id'] : 0);
		if ($purchase_no === '' || !$vendor_id) {
			$this->_json(array('success' => false, 'message' => 'purchase_no and vendor_id required'), 422);
		}

		$lines = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no))->result_array();
		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Purchase request not found'), 404);
		}

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$selected = 0;
		foreach ($lines as $line) {
			$pr_id = (int)$line['purchase_request_id'];
			$quote = $this->db->get_where('purchase_request_prices', array(
				'purchase_request_id' => $pr_id,
				'vendor_id' => $vendor_id,
			))->row_array();
			if (!$quote) continue; // partial coverage allowed
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_request_prices', array('approve' => 0));
			$this->db->where('purchase_request_price_id', $quote['purchase_request_price_id'])
				->update('purchase_request_prices', array('approve' => 1));
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_requests', array(
				'purchase_from' => $vendor_id,
				'purchase_price' => $quote['price'],
				'purchased' => 0,
				'quote_select_by' => $name,
				'quote_select_at' => $now,
			));
			$selected++;
		}

		if (!$selected) {
			$this->_json(array(
				'success' => false,
				'message' => 'This vendor has no quotation on any item.',
			), 422);
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Quotation selected for ' . $selected . ' item(s)',
			'selected_lines' => $selected,
			'vendor_id' => $vendor_id,
			'quote_select_by' => $name,
			'quote_select_at' => $now,
		));
	}

	public function finalise_quotation()
	{
		$body = $this->_body();
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		if ($purchase_no === '') $this->_json(array('success' => false, 'message' => 'purchase_no required'), 422);

		$lines = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no))->result_array();
		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Purchase request not found'), 404);
		}
		$missing = 0;
		foreach ($lines as $line) {
			if (empty($line['purchase_from']) || (float)$line['purchase_from'] <= 0) $missing++;
		}
		if ($missing > 0) {
			$this->_json(array(
				'success' => false,
				'message' => 'Every item needs a selected vendor before finalise (' . $missing . ' missing).',
			), 422);
		}

		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		if ($name === '') $name = 'POS';
		$now = date('Y-m-d H:i:s');
		$update = array('final' => 1);
		if ($this->db->field_exists('qoutation_approve_by', 'purchase_requests')) {
			$update['qoutation_approve_by'] = $name;
		}
		if ($this->db->field_exists('final_approve_at', 'purchase_requests')) {
			$update['final_approve_at'] = $now;
		}
		$this->db->where('purchase_no', $purchase_no)->update('purchase_requests', $update);
		$this->_json(array(
			'success' => true,
			'updated' => $this->db->affected_rows(),
			'qoutation_approve_by' => $name,
			'final_approve_at' => $now,
		));
	}

	// ─── Purchase orders ────────────────────────────────────

	public function purchase_orders()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('purchase_requests.purchase_no, purchase_requests.title, purchase_requests.campus_id, campuses.campus_name,
			MIN(purchase_requests.purchased) as purchased, COUNT(*) as line_count,
			SUM(purchase_requests.product_quantity * IFNULL(purchase_requests.purchase_price,0)) as total_amount,
			MAX(purchase_requests.created_at) as created_at,
			MAX(purchase_requests.approve_by) as approve_by,
			MAX(purchase_requests.approved_at) as approved_at,
			MAX(purchase_requests.qoutation_approve_by) as qoutation_approve_by,
			MAX(purchase_requests.final_approve_at) as final_approve_at', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->where('purchase_requests.final', 1);
		$this->db->where('purchase_requests.status !=', 2);
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->group_by('purchase_requests.purchase_no');
		$this->db->order_by('created_at', 'DESC');
		$this->db->limit(200);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function purchase_order_detail()
	{
		$purchase_no = trim((string)$this->input->get('purchase_no'));
		if ($purchase_no === '') $this->_json(array('success' => false, 'message' => 'purchase_no required'), 422);
		$this->db->select('purchase_requests.*, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name, vendors.name AS vendor_name, purchase_requests.purchase_from AS vendor_id', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = purchase_requests.subroom_id', 'left');
		$this->db->join('vendors', 'vendors.id = purchase_requests.purchase_from', 'left');
		$this->db->where('purchase_requests.purchase_no', $purchase_no);
		$this->db->where('purchase_requests.final', 1);
		$lines = $this->db->get()->result_array();

		$agreements = array();
		if ($this->db->table_exists('payment_aggrements') && $purchase_no !== '') {
			$agreements = $this->db->get_where('payment_aggrements', array('purchase_no' => $purchase_no))->result_array();
		}
		$this->_json(array('success' => true, 'data' => array('lines' => $lines, 'payments' => $agreements)));
	}

	public function set_purchase_prices()
	{
		$body = $this->_body();
		$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : array();
		foreach ($items as $item) {
			$id = (int)$item['purchase_request_id'];
			$upd = array(
				'purchase_price' => isset($item['purchase_price']) ? (float)$item['purchase_price'] : 0,
			);
			if (isset($item['vendor_id']) && (int)$item['vendor_id'] > 0) {
				$upd['purchase_from'] = (int)$item['vendor_id'];
			}
			$this->db->where('purchase_request_id', $id)->update('purchase_requests', $upd);
		}
		$this->_json(array('success' => true));
	}

	public function payment_agreement()
	{
		$body = $this->_body();
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		$vendor_id = (int)(isset($body['vendor_id']) ? $body['vendor_id'] : 0);
		$installments = isset($body['installments']) && is_array($body['installments']) ? $body['installments'] : array();
		// append=true → add more installments on existing agreement (only while remaining > 0)
		$append = !empty($body['append']);
		if ($purchase_no === '' || !count($installments)) {
			$this->_json(array('success' => false, 'message' => 'purchase_no and installments required'), 422);
		}
		$lines = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no, 'final' => 1))->result_array();
		if (!count($lines)) $this->_json(array('success' => false, 'message' => 'PO not found'), 404);
		foreach ($lines as $line) {
			if ((int)$line['status'] === 2) {
				$this->_json(array('success' => false, 'message' => 'Cannot add installments — purchase request is cancelled'), 422);
			}
		}
		if (!$vendor_id) {
			foreach ($lines as $line) {
				if (!empty($line['purchase_from'])) {
					$vendor_id = (int)$line['purchase_from'];
					break;
				}
			}
		}
		if (!$vendor_id) $this->_json(array('success' => false, 'message' => 'vendor_id required (approve a quote first)'), 422);

		// Amount owed to this vendor = qty × purchase_price on their lines
		$vendor_total = 0;
		$vendor_line_count = 0;
		foreach ($lines as $line) {
			if ((int)$line['purchase_from'] === $vendor_id) {
				$vendor_total += (float)$line['product_quantity'] * (float)$line['purchase_price'];
				$vendor_line_count++;
			}
		}
		if ($vendor_line_count === 0) {
			$this->_json(array('success' => false, 'message' => 'This vendor has no selected lines on this PO'), 422);
		}

		$existing = 0;
		if ($this->db->table_exists('payment_aggrements')) {
			$existing_rows = $this->db->get_where('payment_aggrements', array(
				'purchase_no' => $purchase_no,
				'vendor_id' => $vendor_id,
			))->result_array();
			foreach ($existing_rows as $er) {
				$existing += (float)$er['amount'];
			}
		}
		$remaining = round($vendor_total - $existing, 2);
		if ($remaining < 0) $remaining = 0;

		$new_sum = 0;
		$valid_installments = array();
		foreach ($installments as $inst) {
			$amount = isset($inst['amount']) ? (float)$inst['amount'] : 0;
			$due = isset($inst['due_date']) ? trim((string)$inst['due_date']) : (isset($inst['date']) ? trim((string)$inst['date']) : '');
			if ($amount <= 0 || $due === '') continue;
			$valid_installments[] = array(
				'amount' => $amount,
				'due' => $due,
				'comment' => isset($inst['comment']) ? $inst['comment'] : '',
			);
			$new_sum += $amount;
		}
		if (!count($valid_installments)) {
			$this->_json(array('success' => false, 'message' => 'Each installment needs amount and due date'), 422);
		}

		if ($vendor_total > 0 && $remaining <= 0.009) {
			$this->_json(array(
				'success' => false,
				'message' => 'Full amount already covered by installments for this vendor (' . number_format($vendor_total, 2, '.', '') . '). No more installments allowed.',
				'vendor_total' => $vendor_total,
				'agreed_amount' => $existing,
				'remaining_amount' => 0,
			), 422);
		}
		if ($vendor_total > 0 && round($new_sum, 2) > $remaining + 0.01) {
			$this->_json(array(
				'success' => false,
				'message' => 'Installments exceed remaining amount for this vendor. Remaining: ' . number_format($remaining, 2, '.', '') . ' (owed ' . number_format($vendor_total, 2, '.', '') . ', already agreed ' . number_format($existing, 2, '.', '') . ').',
				'vendor_total' => $vendor_total,
				'agreed_amount' => $existing,
				'remaining_amount' => $remaining,
				'new_sum' => $new_sum,
			), 422);
		}

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$added = 0;

		foreach ($valid_installments as $inst) {
			$row = array(
				'amount' => $inst['amount'],
				'date' => $inst['due'],
				'comment' => $inst['comment'],
				'vendor_id' => $vendor_id,
				'purchase_no' => $purchase_no,
				'image' => '',
				'paid' => 0,
				'created_by' => $name,
				'created_at' => $now,
			);
			$this->db->insert('payment_aggrements', $row);
			$added++;
		}

		$pr_upd = array(
			'purchased' => 1,
			'payment_agree_by' => $name,
			'payment_agree_at' => $now,
		);
		$this->db->where(array('purchase_no' => $purchase_no, 'purchase_from' => $vendor_id))
			->update('purchase_requests', $pr_upd);

		$agreed_after = round($existing + $new_sum, 2);
		$remaining_after = round($vendor_total - $agreed_after, 2);
		if ($remaining_after < 0) $remaining_after = 0;

		$this->_json(array(
			'success' => true,
			'added' => $added,
			'append' => $append ? 1 : 0,
			'vendor_total' => $vendor_total,
			'agreed_amount' => $agreed_after,
			'remaining_amount' => $remaining_after,
			'agreement_full' => ($vendor_total > 0 && $agreed_after + 0.009 >= $vendor_total) ? 1 : 0,
			'payment_agree_by' => $name,
			'payment_agree_at' => $now,
			'message' => ($remaining_after <= 0.009 && $vendor_total > 0)
				? 'Payment agreement complete for this vendor'
				: ($append ? 'Extra installments added' : 'Payment agreement saved'),
		));
	}

	// ─── Payments ───────────────────────────────────────────

	public function payments()
	{
		$paid = $this->input->get('paid');
		// Real columns: payment_aggrement_id, amount, date, vendor_id, purchase_no, paid, …
		$this->db->select('payment_aggrements.*, payment_aggrements.payment_aggrement_id AS id, payment_aggrements.date AS due_date, vendors.name AS vendor_name, vendors.shop_name AS shop_name, vendors.phone AS vendor_phone,
			(SELECT pr.title FROM purchase_requests pr WHERE pr.purchase_no = payment_aggrements.purchase_no LIMIT 1) AS title', false);
		$this->db->from('payment_aggrements');
		$this->db->join('vendors', 'vendors.id = payment_aggrements.vendor_id', 'left');
		if ($paid === '0' || $paid === '1') {
			$this->db->where('payment_aggrements.paid', (int)$paid);
		}
		$this->db->order_by('payment_aggrements.date', 'ASC');
		$this->db->limit(300);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function pay_installment()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : (isset($body['payment_aggrement_id']) ? $body['payment_aggrement_id'] : 0));
		// mode: pay (default) | waive — waive = vendor discount / forgiven, no cash out
		$mode = isset($body['mode']) ? trim((string)$body['mode']) : 'pay';
		$note = isset($body['note']) ? trim((string)$body['note']) : '';
		// paid_type: cash (default) | bank — same as legacy Inventory::payment_paid
		$paid_type = isset($body['paid_type']) ? trim((string)$body['paid_type']) : 'cash';
		if ($paid_type !== 'bank') $paid_type = 'cash';
		$transaction_id = isset($body['transaction_id']) ? (int)$body['transaction_id'] : 0;
		$proof_image = isset($body['proof_image']) ? trim((string)$body['proof_image']) : '';
		if ($proof_image !== '' && preg_match('#^(s3/)?[A-Za-z0-9][A-Za-z0-9._-]*$#', $proof_image) !== 1) {
			$this->_json(array('success' => false, 'message' => 'Invalid payment proof image'), 422);
		}
		$expense_date = isset($body['date']) ? trim((string)$body['date']) : date('Y-m-d');
		if ($expense_date === '') $expense_date = date('Y-m-d');

		if (!$id) $this->_json(array('success' => false, 'message' => 'id required'), 422);
		$row = $this->db->get_where('payment_aggrements', array('payment_aggrement_id' => $id))->row_array();
		if (!$row) {
			$row = $this->db->get_where('payment_aggrements', array('id' => $id))->row_array();
		}
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (!empty($row['paid'])) $this->_json(array('success' => false, 'message' => 'Already settled'), 409);

		$pk_col = isset($row['payment_aggrement_id']) ? 'payment_aggrement_id' : 'id';
		$pk = isset($row['payment_aggrement_id']) ? (int)$row['payment_aggrement_id'] : (int)$row['id'];
		$amount = (float)$row['amount'];
		$purchase_no = isset($row['purchase_no']) ? $row['purchase_no'] : '';

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$user_id = (int)$this->current_user['user_id'];
		$now = date('Y-m-d H:i:s');
		$upd = array(
			'paid' => 1,
			'paid_by' => $name,
			'paid_at' => $now,
		);

		if ($mode === 'waive') {
			$comment = isset($row['comment']) ? trim((string)$row['comment']) : '';
			$waive_note = $note !== '' ? $note : 'Vendor discount / waived — no cash paid';
			$upd['comment'] = $comment !== '' ? ($comment . ' | ' . $waive_note) : $waive_note;
			$upd['paid_type'] = 'waive';
			$this->db->where($pk_col, $pk)->update('payment_aggrements', $upd);
			$this->_json(array(
				'success' => true,
				'message' => 'Installment waived (no petty cash / bank cut)',
				'mode' => 'waive',
				'paid_by' => $name,
				'paid_at' => $now,
			));
		}

		// ── mode=pay: expense + petty cash / bank (legacy Inventory::payment_paid) ──
		$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
		if (!$campus_id && $purchase_no !== '') {
			$pr = $this->db->get_where('purchase_requests', array('purchase_no' => $purchase_no))->row_array();
			if ($pr) $campus_id = (int)$pr['campus_id'];
		}
		if (!$campus_id) {
			$this->_json(array('success' => false, 'message' => 'campus_id required for expense'), 422);
		}

		if (!$this->db->table_exists('default_expense_category_inventory')) {
			$this->_json(array('success' => false, 'message' => 'Default expense category table missing'), 500);
		}
		$default_expense_category = $this->db->get('default_expense_category_inventory')->result_array();
		if (!count($default_expense_category)) {
			$this->_json(array(
				'success' => false,
				'message' => 'Kindly choose Default Expense Category in Inventory Rules.',
			), 422);
		}
		$expense_category_id = (int)$default_expense_category[0]['expense_category_id'];

		$bank_row = null;
		if ($paid_type === 'bank') {
			if (!$transaction_id) {
				$this->_json(array(
					'success' => false,
					'message' => 'Select a bank transaction for this payment.',
				), 422);
			}
			if (!$this->db->table_exists('bank_reconciliation_statement')) {
				$this->_json(array('success' => false, 'message' => 'Bank statement entries are unavailable'), 500);
			}
			$bank_row = $this->db->get_where('bank_reconciliation_statement', array('id' => $transaction_id))->row_array();
			if (!$bank_row) {
				$this->_json(array('success' => false, 'message' => 'Bank statement entry not found'), 404);
			}
			if (!empty($bank_row['expense_id'])) {
				$this->_json(array('success' => false, 'message' => 'This bank statement entry is already tagged'), 422);
			}
			$bank_debit = $this->_bank_debit($bank_row);
			if ($bank_debit <= 0 || abs($bank_debit - $amount) > 0.01) {
				$this->_json(array(
					'success' => false,
					'message' => 'Selected bank debit must exactly match installment amount ' . number_format($amount, 2),
				), 422);
			}
			if (!empty($bank_row['trans_date'])) {
				$expense_date = date('Y-m-d', strtotime($bank_row['trans_date']));
			}
		} else {
			$petty = $this->db->get_where('petty_cash_college_wise', array(
				'assign_to' => $user_id,
				'petty_status' => 1,
			))->row_array();
			if (!$petty) {
				$petty = $this->db->get_where('petty_cash_college_wise', array(
					'assign_to' => $user_id,
				))->row_array();
			}
			if (!$petty) {
				$this->_json(array(
					'success' => false,
					'message' => 'No petty cash account assigned to you. Cannot pay from cash.',
				), 422);
			}
			$user_petty_cash = function_exists('pettycash_statement')
				? (float)pettycash_statement($petty['id'])
				: (float)$petty['remaining_amount'];
			if ($user_petty_cash < $amount) {
				$this->_json(array(
					'success' => false,
					'message' => 'Insufficient petty cash. Balance: ' . number_format($user_petty_cash, 0) . ', needed: ' . number_format($amount, 0) . '. Kindly add cash first.',
				), 422);
			}
		}

		$purpose = 'Payment Against Purchase Request No.' . $purchase_no;
		$expense = array(
			'date' => $expense_date,
			'actual_date' => $now,
			'title' => 'Purchase Order',
			'image' => $proof_image,
			'amount' => $amount,
			'add_by' => $name,
			'add_by_id' => $user_id,
			'last_edit' => $name,
			'expense_category_id' => $expense_category_id,
			'campus_id' => $campus_id,
			'purpose' => $purpose,
			'approved_status' => 1,
			'payment_type' => $paid_type,
			'paid_type' => $paid_type,
			'purchase_no' => $purchase_no,
			'month_year' => '',
			'class' => 0,
			'council_exam_no' => '',
			'clear_by' => '',
			'upload_image' => $proof_image !== '' ? 1 : 0,
		);
		// Link to construction project when PR is project-tagged (for expense daily closing)
		if ($purchase_no !== '' && $this->db->table_exists('purchase_requests')
			&& $this->db->field_exists('project_id', 'purchase_requests')
			&& $this->db->field_exists('construction_project_id', 'expenses')) {
			$pr_proj = $this->db->query(
				'SELECT project_id FROM purchase_requests
				 WHERE purchase_no = ? AND project_id IS NOT NULL AND project_id > 0
				 LIMIT 1',
				array($purchase_no)
			)->row_array();
			if ($pr_proj) {
				$expense['construction_project_id'] = (int)$pr_proj['project_id'];
				if ($this->db->field_exists('construction_source', 'expenses')) {
					$expense['construction_source'] = 'purchase';
				}
			}
		}
		$this->db->insert('expenses', $expense);
		$expense_id = (int)$this->db->insert_id();
		if (!$expense_id) {
			$this->_json(array('success' => false, 'message' => 'Failed to create expense'), 500);
		}

		if ($paid_type === 'cash') {
			$this->db->set('remaining_amount', 'remaining_amount - ' . $amount, false);
			$this->db->where('assign_to', $user_id);
			$this->db->update('petty_cash_college_wise');
		} else {
			$this->db->where('id', $transaction_id)
				->where('(expense_id IS NULL OR expense_id = 0)', null, false)
				->update('bank_reconciliation_statement', array('expense_id' => $expense_id));
			if ($this->db->affected_rows() < 1) {
				$this->db->where('expense_id', $expense_id)->delete('expenses');
				$this->_json(array('success' => false, 'message' => 'This bank statement entry was tagged by someone else'), 409);
			}
		}

		$upd['paid_type'] = $paid_type;
		if ($proof_image !== '' && $this->db->field_exists('image', 'payment_aggrements')) {
			$upd['image'] = $proof_image;
		}
		$this->db->where($pk_col, $pk)->update('payment_aggrements', $upd);
		$this->_json(array(
			'success' => true,
			'message' => $paid_type === 'cash'
				? 'Paid — expense created and petty cash reduced'
				: 'Paid — expense created and linked to bank transaction',
			'mode' => 'pay',
			'paid_type' => $paid_type,
			'expense_id' => $expense_id,
			'paid_by' => $name,
			'paid_at' => $now,
		));
	}

	/** Active bank accounts for inventory-payment bank reconciliation. */
	public function bank_accounts()
	{
		if (!$this->db->table_exists('accounts')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$rows = $this->db->query(
			"SELECT id, account_name, account_title FROM accounts
			 WHERE type = '1' OR type = 1 ORDER BY account_title ASC, account_name ASC"
		)->result_array();
		$out = array();
		foreach ($rows as $row) {
			$title = trim((string)(isset($row['account_title']) ? $row['account_title'] : ''));
			$name = trim((string)(isset($row['account_name']) ? $row['account_name'] : ''));
			$out[] = array(
				'id' => (int)$row['id'],
				'account_name' => $name,
				'account_title' => $title,
				// account_name holds the bank's actual name; keep the account title as
				// supporting detail so duplicate titles remain distinguishable.
				'label' => $name !== ''
					? ($title !== '' ? $name . ' (' . $title . ')' : $name)
					: ($title !== '' ? $title : ('Account #' . $row['id'])),
			);
		}
		$this->_json(array('success' => true, 'data' => $out));
	}

	/** Untagged statement debit rows used to pay an inventory installment. */
	public function bank_day_entries()
	{
		$account_id = (int)$this->input->get('account_id');
		$date = trim((string)$this->input->get('date'));
		if ($account_id <= 0 || $date === '') {
			$this->_json(array('success' => false, 'message' => 'account_id and date required'), 422);
		}
		if (!$this->db->table_exists('bank_reconciliation_statement')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$rows = $this->db->query(
			"SELECT id, account_id, trans_date, description, reference_no, statement_no, debit, credit, balance
			 FROM bank_reconciliation_statement
			 WHERE account_id = ? AND DATE(trans_date) = ?
			   AND (expense_id IS NULL OR expense_id = 0)
			   AND CAST(REPLACE(COALESCE(debit, '0'), ',', '') AS DECIMAL(18,2)) > 0
			 ORDER BY id ASC LIMIT 500",
			array($account_id, $date)
		)->result_array();
		foreach ($rows as &$row) {
			$row['id'] = (int)$row['id'];
			$row['account_id'] = (int)$row['account_id'];
			$row['debit'] = $this->_bank_debit($row);
			$row['trans_date'] = !empty($row['trans_date']) ? date('Y-m-d', strtotime($row['trans_date'])) : $date;
		}
		unset($row);
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/** Reduce / correct installment amount before pay (e.g. partial vendor discount). */
	public function update_installment()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : (isset($body['payment_aggrement_id']) ? $body['payment_aggrement_id'] : 0));
		$amount = isset($body['amount']) ? (float)$body['amount'] : -1;
		if (!$id) $this->_json(array('success' => false, 'message' => 'id required'), 422);
		if ($amount < 0) $this->_json(array('success' => false, 'message' => 'amount required'), 422);

		$row = $this->db->get_where('payment_aggrements', array('payment_aggrement_id' => $id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (!empty($row['paid'])) $this->_json(array('success' => false, 'message' => 'Already settled — cannot edit'), 409);

		$upd = array('amount' => (int)round($amount));
		if (isset($body['comment'])) $upd['comment'] = trim((string)$body['comment']);
		$this->db->where('payment_aggrement_id', $id)->update('payment_aggrements', $upd);
		$this->_json(array('success' => true, 'message' => 'Installment updated', 'amount' => $upd['amount']));
	}

	/**
	 * Undo a mistaken waive — reopens installment as unpaid (no expense/petty-cash involved).
	 * Cash/bank paid installments cannot be undone here.
	 */
	public function unwaive_installment()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : (isset($body['payment_aggrement_id']) ? $body['payment_aggrement_id'] : 0));
		if (!$id) $this->_json(array('success' => false, 'message' => 'id required'), 422);

		$this->_ensure_journey_audit_columns();
		$row = $this->db->get_where('payment_aggrements', array('payment_aggrement_id' => $id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (empty($row['paid'])) {
			$this->_json(array('success' => false, 'message' => 'Installment is already unpaid'), 409);
		}

		$paid_type = isset($row['paid_type']) ? strtolower(trim((string)$row['paid_type'])) : '';
		$comment = isset($row['comment']) ? (string)$row['comment'] : '';
		$is_waive = ($paid_type === 'waive') || (bool)preg_match('/waiv|discount/i', $comment);
		if (!$is_waive) {
			$this->_json(array(
				'success' => false,
				'message' => 'Only waived installments can be reopened. Cash/bank paid entries need expense reversal.',
			), 422);
		}

		// Strip common waive suffixes from comment
		$clean = preg_replace('/\s*\|\s*(Vendor discount\s*\/\s*)?waived[^\|]*$/i', '', $comment);
		$clean = preg_replace('/^\s*(Vendor discount\s*\/\s*)?waived[^\|]*$/i', '', trim((string)$clean));
		$clean = trim((string)$clean);

		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$note = 'Waive undone by ' . $name . ' on ' . $now;
		$upd = array(
			'paid' => 0,
			'paid_type' => null,
			'paid_by' => null,
			'paid_at' => null,
			'comment' => $clean !== '' ? ($clean . ' | ' . $note) : $note,
		);
		$this->db->where('payment_aggrement_id', $id)->update('payment_aggrements', $upd);
		$this->_json(array(
			'success' => true,
			'message' => 'Waive undone — installment is unpaid again',
			'id' => $id,
		));
	}

	// ─── Gate / GRN ─────────────────────────────────────────

	/** A supplier shortfall closes delivery only. Never create stock or settle money here. */
	public function gate_waiver()
	{
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			$this->_json(array('success' => false, 'message' => 'POST required'), 405);
		}
		if (!$this->_access_flag('purchase_orders')) {
			$this->_json(array('success' => false, 'message' => 'Purchase order access required'), 403);
		}
		$body = $this->_body();
		$id = isset($body['purchase_request_id']) ? filter_var($body['purchase_request_id'], FILTER_VALIDATE_INT) : 0;
		$qty = isset($body['quantity']) ? filter_var($body['quantity'], FILTER_VALIDATE_INT) : 0;
		$action = isset($body['action']) ? $body['action'] : '';
		$reason = isset($body['reason']) && is_string($body['reason']) ? trim($body['reason']) : '';
		if ($id <= 0 || $qty <= 0 || !in_array($action, array('waive','undo'), true)
			|| ($action === 'waive' && !preg_match('/^.{1,255}$/usD', $reason))) {
			$this->_json(array('success' => false, 'message' => 'Check the quantity and enter a reason (1–255 characters).'), 422);
		}
		if (!$this->db->field_exists('gate_waived_qty', 'purchase_requests')) {
			$this->_json(array('success' => false, 'message' => 'Gate waiver migration required'), 503);
		}
		$result = $this->_save_gate_waiver($id, $qty, $action, $reason);
		$this->_json($result, $result['success'] ? 200 : 409);
	}

	private function _save_gate_waiver($id, $qty, $action, $reason)
	{
		$undo = $action === 'undo';
		$this->db->trans_begin();
		$line = $this->db->query('SELECT * FROM purchase_requests WHERE purchase_request_id = ? FOR UPDATE', array($id))->row_array();
		if (!$line || (!$this->_is_admin() && !in_array((int)$line['campus_id'], $this->_pr_campus_ids(), true))
			|| (int)$line['status'] !== 1 || empty($line['purchased']) || !empty($line['cancelled_at'])) {
			$this->db->trans_rollback();
			return array('success' => false, 'message' => 'Purchase line unavailable');
		}
		$received = (int)$line['gate_received_qty'];
		$waived = (int)$line['gate_waived_qty'];
		if ($qty <= 0 || $received < 0 || (int)$line['product_quantity'] - $received !== $qty
			|| ($undo ? ($waived !== $qty || empty($line['gate_approval']) || empty($line['approval']))
				: ($waived || !empty($line['gate_approval']) || !empty($line['approval'])))) {
			$this->db->trans_rollback();
			return array('success' => false, 'message' => 'Delivery changed. Refresh and check the remaining quantity.');
		}
		if ((int)$line['grn_received_qty'] !== $received) {
			$this->db->trans_rollback();
			return array('success' => false, 'message' => 'Gate and stock quantities differ. Reconcile them before closing delivery.');
		}
		$ok = $this->db->where('purchase_request_id', $id)->update('purchase_requests', array(
			'gate_waived_qty' => $undo ? 0 : $qty,
			'gate_waived_by' => $undo ? null : $this->_actor_name(),
			'gate_waived_at' => $undo ? null : date('Y-m-d H:i:s'),
			'gate_waiver_reason' => $undo ? null : $reason,
			'gate_approval' => $undo ? 0 : 1,
			'approval' => $undo ? 0 : 1,
		));
		if (!$ok || $this->db->affected_rows() !== 1 || !$this->db->trans_status()) {
			$this->db->trans_rollback();
			return array('success' => false, 'message' => 'Could not update delivery');
		}
		if (!$this->db->trans_commit()) return array('success' => false, 'message' => 'Refresh to confirm delivery status.');
		return array('success' => true, 'message' => $undo ? 'Delivery reopened' : 'Remaining quantity waived. Stock and payments unchanged.');
	}

	public function gate_queue()
	{
		$this->_ensure_journey_audit_columns();
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('purchase_requests.*, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name, CONCAT(users.first_name," ",users.last_name) as purchased_by_name, vendors.name AS vendor_name', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'inner');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'inner');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = purchase_requests.subroom_id', 'left');
		$this->db->join('users', 'users.user_id = purchase_requests.purchased_by', 'left');
		$this->db->join('vendors', 'vendors.id = purchase_requests.purchase_from', 'left');
		$this->db->where(array('purchase_requests.purchased' => 1, 'gate_approval' => 0));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->order_by('purchase_requests.purchase_request_id', 'DESC');
		$rows = $this->db->get()->result_array();
		foreach ($rows as &$r) {
			$ordered = (int)$r['product_quantity'];
			$got = isset($r['gate_received_qty']) ? (int)$r['gate_received_qty'] : 0;
			if ($got < 0) $got = 0;
			$r['gate_received_qty'] = $got;
			$r['gate_remaining_qty'] = max(0, $ordered - $got);
		}
		unset($r);
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/**
	 * Partial / multi-day gate receive.
	 * Body:
	 *   items: [{ purchase_request_id, quantity }]  — preferred
	 *   OR purchase_request_ids: [id…] — receive remaining qty for each (legacy)
	 *   comment?: string
	 */
	public function gate_approve()
	{
		$body = $this->_body();
		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$comment = isset($body['comment']) ? trim((string)$body['comment']) : '';
		$image_files = isset($body['image_files']) && is_array($body['image_files'])
			? $body['image_files'] : array();
		$image_files = array_slice(array_values(array_unique(array_filter($image_files, function ($file) {
			$file = trim((string)$file);
			return preg_match('#^(s3/)?[A-Za-z0-9][A-Za-z0-9._-]*$#', $file) === 1;
		}))), 0, 8);
		$image_files_json = count($image_files) ? json_encode($image_files) : null;
		$request_key = isset($body['request_key']) ? trim((string)$body['request_key']) : '';
		if (!preg_match('/^[A-Za-z0-9_-]{12,64}$/', $request_key)) $request_key = '';

		$items = array();
		if (isset($body['items']) && is_array($body['items']) && count($body['items'])) {
			foreach ($body['items'] as $it) {
				$pr_id = (int)(isset($it['purchase_request_id']) ? $it['purchase_request_id'] : 0);
				$qty = (int)(isset($it['quantity']) ? $it['quantity'] : 0);
				if ($pr_id > 0 && $qty > 0) {
					$items[] = array('purchase_request_id' => $pr_id, 'quantity' => $qty);
				}
			}
		} else {
			// Legacy: full remaining for selected ids
			$ids = isset($body['purchase_request_ids']) && is_array($body['purchase_request_ids'])
				? $body['purchase_request_ids'] : array();
			if (!count($ids) && !empty($body['purchase_request_id'])) {
				$ids = array((int)$body['purchase_request_id']);
			}
			foreach ($ids as $raw_id) {
				$pr_id = (int)$raw_id;
				if (!$pr_id) continue;
				$pr = $this->db->get_where('purchase_requests', array('purchase_request_id' => $pr_id))->row_array();
				if (!$pr || empty($pr['purchased']) || !empty($pr['gate_approval'])) continue;
				$ordered = (int)$pr['product_quantity'];
				$got = isset($pr['gate_received_qty']) ? (int)$pr['gate_received_qty'] : 0;
				$remain = max(0, $ordered - $got);
				if ($remain > 0) {
					$items[] = array('purchase_request_id' => $pr_id, 'quantity' => $remain);
				}
			}
		}

		if (!count($items)) {
			$this->_json(array(
				'success' => false,
				'message' => 'Select items and enter quantity that arrived today',
			), 422);
		}

		$updated = 0;
		$completed = 0;
		$entries = array();
		$request_key_checked = false;
		$this->db->trans_begin();
		foreach ($items as $it) {
			$pr_id = (int)$it['purchase_request_id'];
			$qty = (int)$it['quantity'];
			$pr = $this->db->query(
				'SELECT * FROM purchase_requests WHERE purchase_request_id = ? FOR UPDATE',
				array($pr_id)
			)->row_array();
			if (!$pr) {
				$this->db->trans_rollback();
				$this->_json(array('success' => false, 'message' => 'Line not found: ' . $pr_id), 404);
			}
			if (!$request_key_checked && $request_key !== '') {
				$request_key_checked = true;
				$duplicate = $this->db->get_where('purchase_gate_receives', array('request_key' => $request_key))->row_array();
				if ($duplicate) {
					$this->db->trans_commit();
					$this->_json(array(
						'success' => true,
						'duplicate' => true,
						'message' => 'Gate entry was already saved; duplicate request ignored',
					));
				}
			}
			if (empty($pr['purchased'])) {
				$this->db->trans_rollback();
				$this->_json(array('success' => false, 'message' => 'Payment agreement not done yet'), 422);
			}
			if (!empty($pr['gate_approval']) || !empty($pr['gate_waived_qty'])) {
				$this->db->trans_rollback();
				$this->_json(array(
					'success' => false,
					'message' => 'Delivery already closed (line ' . $pr_id . ')',
				), 409);
			}
			$ordered = (int)$pr['product_quantity'];
			$got = isset($pr['gate_received_qty']) ? (int)$pr['gate_received_qty'] : 0;
			if ($got < 0) $got = 0;
			$remain = max(0, $ordered - $got);
			if ($qty > $remain) {
				$this->db->trans_rollback();
				$this->_json(array(
					'success' => false,
					'message' => 'Qty too high for ' . (isset($pr['purchase_no']) ? $pr['purchase_no'] : 'item')
						. ' — remaining ' . $remain,
				), 422);
			}
			$new_got = $got + $qty;
			$fully = $new_got >= $ordered ? 1 : 0;
			/*
			 * A gate approval is the physical receipt confirmation. Stock the exact
			 * received batch immediately (including partial deliveries), rather than
			 * waiting for the whole line to arrive. This is intentionally before the
			 * line is marked fully approved: $approval remains the "all received"
			 * flag used by the journey UI.
			 */
			$grn_got = isset($pr['grn_received_qty']) ? (int)$pr['grn_received_qty'] : 0;
			if ($grn_got < 0) $grn_got = 0;
			$stock_qty = min($qty, max(0, $ordered - $grn_got));
			if ($stock_qty <= 0) {
				$this->db->trans_rollback();
				$this->_json(array('success' => false, 'message' => 'This received quantity is already entered in stock (line ' . $pr_id . ')'), 409);
			}
			$sale_amount = (float)(isset($pr['purchase_price']) ? $pr['purchase_price'] : 0);
			$inserted_product_ids = array();
			for ($i = 0; $i < $stock_qty; $i++) {
				$this->db->insert('products', $this->_product_insert_row(array(
					'product_name_id' => $pr['product_name_id'],
					'campus_id' => (int)$pr['campus_id'],
					'room_id' => (int)$pr['room_id'],
					'subroom_id' => (int)$pr['subroom_id'],
					'sale_amount' => $sale_amount,
					'saleable' => 0,
					'purchase_no' => isset($pr['purchase_no']) ? $pr['purchase_no'] : '',
					'estimated_price' => (int)round($sale_amount),
				)));
				$inserted_product_ids[] = (int)$this->db->insert_id();
			}
			$new_grn_got = $grn_got + $stock_qty;
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_requests', array(
				'gate_received_qty' => $new_got,
				'gate_approval' => $fully,
				'grn_received_qty' => $new_grn_got,
				'approval' => $new_grn_got >= $ordered ? 1 : 0,
				'gate_approve_by' => $name,
				'gate_approve_at' => $now,
				'grn_by' => $name,
				'grn_at' => $now,
			));
			$this->db->insert('purchase_gate_receives', array(
				'purchase_request_id' => $pr_id,
				'purchase_no' => isset($pr['purchase_no']) ? $pr['purchase_no'] : '',
				'quantity' => $qty,
				'received_by' => $name,
				'received_at' => $now,
				'comment' => $comment,
				'images_json' => $image_files_json,
				'request_key' => $request_key !== '' ? $request_key : null,
			));
			$gate_receive_id = (int)$this->db->insert_id();
			if ($gate_receive_id > 0 && count($inserted_product_ids)
				&& $this->db->field_exists('gate_receive_id', 'products')) {
				$this->db->where_in('product_id', $inserted_product_ids)
					->update('products', array('gate_receive_id' => $gate_receive_id));
			}
			$updated++;
			if ($fully) $completed++;
			$entries[] = array(
				'purchase_request_id' => $pr_id,
				'quantity' => $qty,
				'grn_quantity' => $stock_qty,
				'gate_received_qty' => $new_got,
				'grn_received_qty' => $new_grn_got,
				'gate_approval' => $fully,
			);
		}
		if ($this->db->trans_status() === false) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Gate entry could not be saved'), 500);
		}
		$this->db->trans_commit();

		$this->_json(array(
			'success' => true,
			'updated' => $updated,
			'completed_lines' => $completed,
			'received_by' => $name,
			'received_at' => $now,
			'entries' => $entries,
			'message' => $completed === $updated && $updated > 0
				? 'Gate entry saved — GRN created and received stock added to inventory'
				: 'Gate entry saved — received stock added to inventory; more can arrive later',
		));
	}

	/** Reverse one mistaken gate receipt and its corresponding available stock. */
	public function gate_receive_reverse($id = 0)
	{
		$id = (int)$id;
		if (!$id) $this->_json(array('success' => false, 'message' => 'Gate receive id required'), 422);
		if (!$this->_is_admin()
			&& !$this->_access_flag('grn_gate_approval')
			&& !$this->_access_flag('grn_approval')) {
			$this->_json(array('success' => false, 'message' => 'You do not have permission to reverse gate entries'), 403);
		}

		$this->_ensure_journey_audit_columns();
		$body = $this->_body();
		$reason = isset($body['reason']) ? trim((string)$body['reason']) : '';
		if ($reason === '') $reason = 'Mistaken gate entry';
		$reason = substr($reason, 0, 255);

		$this->db->trans_begin();
		$receive = $this->db->query(
			'SELECT * FROM purchase_gate_receives WHERE id = ? FOR UPDATE',
			array($id)
		)->row_array();
		if (!$receive) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Gate receive entry not found'), 404);
		}
		if (!empty($receive['reversed_at'])) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'This gate entry is already reversed'), 409);
		}

		$pr_id = (int)$receive['purchase_request_id'];
		$qty = (int)$receive['quantity'];
		$pr = $this->db->query(
			'SELECT * FROM purchase_requests WHERE purchase_request_id = ? FOR UPDATE',
			array($pr_id)
		)->row_array();
		if (!$pr || $qty <= 0) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Linked purchase line is invalid'), 422);
		}

		if (!empty($pr['gate_waived_qty'])) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Undo the quantity waiver before reversing a receipt.'), 409);
		}
		$removed = 0;
		$has_link = $this->db->field_exists('gate_receive_id', 'products');
		$linked_total = 0;
		if ($has_link) {
			$linked_total = (int)$this->db->where('gate_receive_id', $id)->count_all_results('products');
		}
		if ($linked_total > 0) {
			$available = (int)$this->db
				->where(array('gate_receive_id' => $id, 'consume' => 0, 'sold' => 0, 'status' => 1))
				->count_all_results('products');
			if ($available < $qty) {
				$this->db->trans_rollback();
				$this->_json(array('success' => false, 'message' => 'Cannot reverse: some stock from this receipt has already been used, sold, moved, or cleared'), 409);
			}
			$this->db->where(array('gate_receive_id' => $id, 'consume' => 0, 'sold' => 0, 'status' => 1))->delete('products');
			$removed = $this->db->affected_rows();
		} else {
			// Legacy receipts predate gate_receive_id. Match the exact PR product and
			// original location, then remove the newest still-available units only.
			$params = array(
				isset($pr['purchase_no']) ? $pr['purchase_no'] : '',
				(int)$pr['product_name_id'], (int)$pr['campus_id'],
				(int)$pr['room_id'], (int)$pr['subroom_id'],
			);
			$where = 'purchase_no = ? AND product_name_id = ? AND campus_id = ? AND room_id = ? AND subroom_id = ? AND consume = 0 AND sold = 0 AND status = 1';
			$count_row = $this->db->query('SELECT COUNT(*) AS qty FROM products WHERE ' . $where, $params)->row_array();
			$available = $count_row ? (int)$count_row['qty'] : 0;
			if ($available < $qty) {
				$this->db->trans_rollback();
				$this->_json(array('success' => false, 'message' => 'Cannot reverse: enough unused stock from this legacy receipt is not available'), 409);
			}
			$this->db->query(
				'DELETE FROM products WHERE ' . $where . ' ORDER BY product_id DESC LIMIT ' . $qty,
				$params
			);
			$removed = $this->db->affected_rows();
		}

		if ($removed !== $qty) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Stock reversal count did not match the gate entry'), 409);
		}

		$ordered = (int)$pr['product_quantity'];
		$new_gate = max(0, (int)$pr['gate_received_qty'] - $qty);
		$new_grn = max(0, (int)$pr['grn_received_qty'] - $qty);
		$this->db->where('purchase_request_id', $pr_id)->update('purchase_requests', array(
			'gate_received_qty' => $new_gate,
			'grn_received_qty' => $new_grn,
			'gate_approval' => $new_gate >= $ordered ? 1 : 0,
			'approval' => $new_grn >= $ordered ? 1 : 0,
		));
		$this->db->where('id', $id)->update('purchase_gate_receives', array(
			'reversed_by' => $this->_actor_name(),
			'reversed_at' => date('Y-m-d H:i:s'),
			'reversal_reason' => $reason,
		));

		if ($this->db->trans_status() === false) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Gate reversal failed'), 500);
		}
		$this->db->trans_commit();
		$this->_json(array(
			'success' => true,
			'reversed_quantity' => $qty,
			'message' => 'Gate entry reversed and ' . $qty . ' stock units removed',
		));
	}

	public function grn_queue()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('purchase_requests.*, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name');
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'inner');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'inner');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = purchase_requests.subroom_id', 'left');
		$this->db->where(array('purchase_requests.purchased' => 1, 'gate_approval' => 1, 'approval' => 0));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function grn_enter()
	{
		$body = $this->_body();
		$ids = array();
		if (!empty($body['purchase_request_ids']) && is_array($body['purchase_request_ids'])) {
			$ids = array_map('intval', $body['purchase_request_ids']);
		} elseif (!empty($body['purchase_request_id'])) {
			$ids = array((int)$body['purchase_request_id']);
		}
		if (!count($ids)) $this->_json(array('success' => false, 'message' => 'purchase_request_id required'), 422);

		$this->_ensure_journey_audit_columns();
		$name = $this->_actor_name();
		$now = date('Y-m-d H:i:s');
		$total_qty = 0;
		foreach ($ids as $pr_id) {
			$pr = $this->db->get_where('purchase_requests', array('purchase_request_id' => $pr_id))->row_array();
			if (!$pr) continue;
			if (empty($pr['gate_approval']) || !empty($pr['approval']) || !empty($pr['gate_waived_qty'])) continue;

			$qty = max(1, (int)(isset($body['quantity']) ? $body['quantity'] : $pr['product_quantity']));
			$sale_amount = isset($body['sale_amount']) ? (float)$body['sale_amount'] : (float)(isset($pr['purchase_price']) ? $pr['purchase_price'] : 0);
			$saleable = !empty($body['saleable']) ? 1 : 0;
			$qr = isset($body['qr_code']) ? trim($body['qr_code']) : '';
			$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : (int)$pr['campus_id'];
			$room_id = isset($body['room_id']) && (int)$body['room_id'] > 0 ? (int)$body['room_id'] : (int)$pr['room_id'];
			$subroom_id = isset($body['subroom_id']) ? (int)$body['subroom_id'] : (int)$pr['subroom_id'];

			for ($i = 0; $i < $qty; $i++) {
				$this->db->insert('products', $this->_product_insert_row(array(
					'product_name_id' => $pr['product_name_id'],
					'campus_id' => $campus_id,
					'room_id' => $room_id,
					'subroom_id' => $subroom_id,
					'sale_amount' => $sale_amount,
					'saleable' => $saleable,
					'qr_code' => $qr,
					'purchase_no' => isset($pr['purchase_no']) ? $pr['purchase_no'] : '',
					'estimated_price' => (int)round($sale_amount),
				)));
			}
			$this->db->where('purchase_request_id', $pr_id)->update('purchase_requests', array(
				'approval' => 1,
				'grn_by' => $name,
				'grn_at' => $now,
			));
			$total_qty += $qty;
		}
		$this->_json(array(
			'success' => true,
			'quantity' => $total_qty,
			'grn_by' => $name,
			'grn_at' => $now,
		));
	}

	// ─── Issue / GIN ────────────────────────────────────────
	// PK column is require_product_request_id (not id); requester column is user_id

	public function issue_requests()
	{
		if (!$this->db->table_exists('require_product_requests')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('require_product_requests.*, require_product_requests.require_product_request_id AS id, campuses.campus_name, product_names.product_name, rooms.room_name, subrooms.subroom_name, CONCAT(users.first_name," ",users.last_name) AS user_name', false);
		$this->db->from('require_product_requests');
		$this->db->join('campuses', 'campuses.campus_id = require_product_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = require_product_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = require_product_requests.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = require_product_requests.subroom_id', 'left');
		$this->db->join('users', 'users.user_id = require_product_requests.user_id', 'left');
		$this->_apply_campus_filter('require_product_requests.campus_id', $campus_id);
		$this->db->order_by('require_product_requests.require_product_request_id', 'DESC');
		$this->db->limit(300);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function create_issue_request()
	{
		if (!$this->db->table_exists('require_product_requests')) {
			$this->_json(array('success' => false, 'message' => 'Issue table missing'), 500);
		}
		$body = $this->_body();
		$lines = isset($body['lines']) && is_array($body['lines']) ? $body['lines'] : array();
		if (!count($lines)) $this->_json(array('success' => false, 'message' => 'lines required'), 422);
		$req = $this->_pir_no();
		foreach ($lines as $line) {
			$this->db->insert('require_product_requests', array(
				'request_no' => $req,
				'user_id' => $this->current_user['user_id'],
				'campus_id' => (int)$line['campus_id'],
				'room_id' => isset($line['room_id']) ? (int)$line['room_id'] : 0,
				'subroom_id' => isset($line['subroom_id']) ? (int)$line['subroom_id'] : 0,
				'product_name_id' => (int)$line['product_name_id'],
				'quantity' => max(1, (int)$line['quantity']),
				'comment' => isset($line['comment']) ? $line['comment'] : '',
				'status' => 0,
				'gin' => 0,
				'grn' => 0,
			));
		}
		$this->_json(array('success' => true, 'request_no' => $req));
	}

	public function approve_issue()
	{
		$body = $this->_body();
		$ids = isset($body['ids']) && is_array($body['ids']) ? $body['ids'] : array();
		$status = isset($body['status']) ? (int)$body['status'] : 1;
		if (!count($ids)) $this->_json(array('success' => false, 'message' => 'ids required'), 422);
		$this->db->where_in('require_product_request_id', array_map('intval', $ids));
		$upd = array(
			'status' => $status,
			'approved_by' => $this->current_user['user_id'],
			'approved_at' => date('Y-m-d H:i:s'),
		);
		// optional destination fields from approve form
		if (isset($body['campus_id'])) $upd['campus_id'] = (int)$body['campus_id'];
		if (isset($body['room_id'])) $upd['room_id'] = (int)$body['room_id'];
		if (isset($body['subroom_id'])) $upd['subroom_id'] = (int)$body['subroom_id'];
		$this->db->update('require_product_requests', $upd);
		$this->_json(array('success' => true));
	}

	public function issue_gin()
	{
		$body = $this->_body();
		$ids = array();
		if (!empty($body['ids']) && is_array($body['ids'])) {
			$ids = array_map('intval', $body['ids']);
		} elseif (!empty($body['id'])) {
			$ids = array((int)$body['id']);
		}
		if (!count($ids)) $this->_json(array('success' => false, 'message' => 'id required'), 422);

		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		foreach ($ids as $id) {
			$req = $this->db->get_where('require_product_requests', array('require_product_request_id' => $id))->row_array();
			if (!$req) continue;
			if ((int)$req['status'] !== 1 || !empty($req['gin'])) continue;

			$qty = (int)$req['quantity'];
			$from_campus = (int)(isset($body['from_campus_id']) ? $body['from_campus_id'] : (isset($body['campus_id']) ? $body['campus_id'] : $req['campus_id']));
			$from_room = (int)(isset($body['from_room_id']) ? $body['from_room_id'] : (isset($body['room_id']) ? $body['room_id'] : 0));

			// Match CI: ensure enough units exist at source campus/room before marking GIN
			$this->db->where(array(
				'product_name_id' => $req['product_name_id'],
				'campus_id' => $from_campus,
				'sold' => 0,
				'consume' => 0,
				'status' => 1,
			));
			if ($from_room) $this->db->where('room_id', $from_room);
			$available = $this->db->count_all_results('products');
			if ($available < $qty) {
				$this->_json(array('success' => false, 'message' => 'Insufficient stock at source for request '.$id), 409);
			}

			$this->db->where('require_product_request_id', $id)->update('require_product_requests', array(
				'gin' => 1,
				'gin_campus_id' => $from_campus,
				'gin_room_id' => $from_room,
				'gin_by' => $name,
				'gin_created_at' => date('Y-m-d H:i:s'),
				'gin_comment' => isset($body['gin_comment']) ? $body['gin_comment'] : '',
			));
		}
		$this->_json(array('success' => true));
	}

	public function issue_grn()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : 0);
		$req = $this->db->get_where('require_product_requests', array('require_product_request_id' => $id))->row_array();
		if (!$req) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (empty($req['gin'])) $this->_json(array('success' => false, 'message' => 'GIN not issued yet'), 409);

		$qty = (int)$req['quantity'];
		$from_campus = (int)$req['gin_campus_id'];
		$from_room = (int)$req['gin_room_id'];
		$to_campus = (int)$req['campus_id'];
		$to_room = (int)$req['room_id'];
		$to_sub = (int)$req['subroom_id'];
		// optional override for destination
		if (!empty($body['campus_id'])) $to_campus = (int)$body['campus_id'];
		if (!empty($body['room_id'])) $to_room = (int)$body['room_id'];
		if (isset($body['subroom_id'])) $to_sub = (int)$body['subroom_id'];

		$moved = 0;
		for ($i = 0; $i < $qty; $i++) {
			$this->db->limit(1);
			$where = array(
				'product_name_id' => $req['product_name_id'],
				'campus_id' => $from_campus,
				'sold' => 0,
				'consume' => 0,
				'status' => 1,
			);
			if ($from_room) $where['room_id'] = $from_room;
			$unit = $this->db->get_where('products', $where)->row_array();
			if (!$unit) break;
			$this->db->where('product_id', $unit['product_id'])->update('products', array(
				'campus_id' => $to_campus,
				'room_id' => $to_room ?: null,
				'subroom_id' => $to_sub ?: null,
			));
			$moved++;
		}
		if ($moved < $qty) {
			$this->_json(array('success' => false, 'message' => 'Could not move full quantity from GIN location'), 409);
		}

		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		$this->db->where('require_product_request_id', $id)->update('require_product_requests', array(
			'grn' => 1,
			'grn_by' => $name,
			'grn_created_at' => date('Y-m-d H:i:s'),
			'grn_comment' => isset($body['grn_comment']) ? $body['grn_comment'] : '',
		));
		$this->_json(array('success' => true, 'moved' => $moved));
	}

	// ─── Move ───────────────────────────────────────────────

	/**
	 * Move stock units.
	 * Legacy modal: { product_id, campus_id, room_id, subroom_id?, quantity } — same campus only.
	 * Panel: { product_name_id, from_campus_id, to_campus_id, from_room_id, to_room_id, … }.
	 * History uses legacy product_history columns (from-location snapshot).
	 */
	public function move_stock()
	{
		$this->_require_inventory_product_action('inventory_move_item', 'Move item');
		$this->_ensure_product_history_move_columns();
		$body = $this->_body();
		$qty = max(1, (int)(isset($body['quantity']) ? $body['quantity'] : 1));
		$seed_id = (int)(isset($body['product_id']) ? $body['product_id'] : 0);
		$move_batch_id = 'mv_' . date('YmdHis') . '_' . mt_rand(1000, 9999);

		// Products modal: { product_id, campus_id, room_id, subroom_id?, quantity }
		if ($seed_id > 0) {
			$seed = $this->db->get_where('products', array('product_id' => $seed_id))->row_array();
			if (!$seed) $this->_json(array('success' => false, 'message' => 'Product not found'), 404);
			$to_campus = (int)(isset($body['campus_id']) ? $body['campus_id'] : $seed['campus_id']);
			$to_room = (int)(isset($body['room_id']) ? $body['room_id'] : 0);
			$to_sub = (int)(isset($body['subroom_id']) ? $body['subroom_id'] : 0);
			if (!$to_campus) $this->_json(array('success' => false, 'message' => 'Campus is required'), 422);
			if (!$to_room) $this->_json(array('success' => false, 'message' => 'Room is required'), 422);
			$this->_assert_campus_access((int)$seed['campus_id']);
			$this->_assert_campus_access($to_campus);

			$moved = $this->_move_units_from_location(
				(int)$seed['product_name_id'],
				(int)$seed['campus_id'],
				(int)$seed['room_id'],
				(int)$seed['subroom_id'],
				$to_campus,
				$to_room,
				$to_sub,
				$qty,
				$move_batch_id
			);
			if ($moved < 1) $this->_json(array('success' => false, 'message' => 'No stock to move'), 409);
			$this->_json(array('success' => true, 'moved' => $moved));
		}

		$product_name_id = (int)(isset($body['product_name_id']) ? $body['product_name_id'] : 0);
		$from_campus = (int)(isset($body['from_campus_id']) ? $body['from_campus_id'] : 0);
		$to_campus = (int)(isset($body['to_campus_id']) ? $body['to_campus_id'] : 0);
		$from_room = (int)(isset($body['from_room_id']) ? $body['from_room_id'] : 0);
		$to_room = (int)(isset($body['to_room_id']) ? $body['to_room_id'] : 0);
		$from_sub = (int)(isset($body['from_subroom_id']) ? $body['from_subroom_id'] : 0);
		$to_sub = (int)(isset($body['to_subroom_id']) ? $body['to_subroom_id'] : 0);

		if (!$product_name_id || !$from_campus || !$to_campus) {
			$this->_json(array('success' => false, 'message' => 'product and campuses required'), 422);
		}
		if (!$to_room) $this->_json(array('success' => false, 'message' => 'Destination room required'), 422);
		$this->_assert_campus_access($from_campus);
		$this->_assert_campus_access($to_campus);

		$moved = $this->_move_units_from_location(
			$product_name_id,
			$from_campus,
			$from_room,
			$from_sub,
			$to_campus,
			$to_room,
			$to_sub,
			$qty,
			$move_batch_id
		);
		if ($moved < 1) $this->_json(array('success' => false, 'message' => 'No stock to move'), 409);
		$this->_json(array('success' => true, 'moved' => $moved));
	}

	/**
	 * Move N available units; write product_history (from + to location) before each update.
	 * Pass exact from_room / from_sub from the seed row when moving a card/group.
	 */
	private function _move_units_from_location($product_name_id, $from_campus, $from_room, $from_sub, $to_campus, $to_room, $to_sub, $qty, $move_batch_id = '')
	{
		$this->_ensure_product_history_move_columns();
		$moved = 0;
		for ($i = 0; $i < $qty; $i++) {
			$this->db->from('products');
			$this->db->where(array(
				'product_name_id' => (int)$product_name_id,
				'campus_id' => (int)$from_campus,
				'sold' => 0,
				'consume' => 0,
				'status' => 1,
			));
			$this->_location_room_sub_where('', (int)$from_room, (int)$from_sub);
			$this->db->order_by('product_id', 'ASC');
			$this->db->limit(1);
			$unit = $this->db->get()->row_array();
			if (!$unit) break;

			if ($this->db->table_exists('product_history')) {
				$hist = array(
					'product_id' => $unit['product_id'],
					'campus_id' => $unit['campus_id'],
					'room_id' => $unit['room_id'] ? $unit['room_id'] : 0,
					'subroom_id' => $unit['subroom_id'] ? $unit['subroom_id'] : 0,
					'product_name_id' => $unit['product_name_id'],
					'added_by' => $this->_actor_name(),
				);
				if ($this->db->field_exists('created_at', 'product_history')) {
					$hist['created_at'] = date('Y-m-d H:i:s');
				}
				if ($this->db->field_exists('to_campus_id', 'product_history')) {
					$hist['to_campus_id'] = (int)$to_campus;
					$hist['to_room_id'] = $to_room ? (int)$to_room : 0;
					$hist['to_subroom_id'] = $to_sub ? (int)$to_sub : 0;
				}
				if ($move_batch_id !== '' && $this->db->field_exists('move_batch_id', 'product_history')) {
					$hist['move_batch_id'] = $move_batch_id;
				}
				$this->db->insert('product_history', $hist);
			}
			$this->db->where('product_id', $unit['product_id'])->update('products', array(
				'campus_id' => (int)$to_campus,
				'room_id' => $to_room ? (int)$to_room : null,
				'subroom_id' => $to_sub ? (int)$to_sub : null,
			));
			$moved++;
		}
		return $moved;
	}

	// ─── Returns ────────────────────────────────────────────
	// Columns: return_product_id, product_name_id, purchase_no, return_product_quantity, amount, user_id, reason, status

	public function returns()
	{
		if (!$this->db->table_exists('return_products')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$status = $this->input->get('status');
		$this->db->select('return_products.*, return_products.return_product_id AS id, return_products.return_product_quantity AS quantity, product_names.product_name, CONCAT(users.first_name," ",users.last_name) AS user_name', false);
		$this->db->from('return_products');
		$this->db->join('product_names', 'product_names.product_name_id = return_products.product_name_id', 'left');
		$this->db->join('users', 'users.user_id = return_products.user_id', 'left');
		if ($status !== null && $status !== '') {
			$this->db->where('return_products.status', (int)$status);
		}
		$this->db->order_by('return_products.return_product_id', 'DESC');
		$this->db->limit(200);
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	public function create_return()
	{
		$body = $this->_body();
		$product_name_id = (int)(isset($body['product_name_id']) ? $body['product_name_id'] : 0);
		$purchase_no = isset($body['purchase_no']) ? trim($body['purchase_no']) : '';
		$qty = max(1, (int)(isset($body['return_product_quantity']) ? $body['return_product_quantity'] : (isset($body['quantity']) ? $body['quantity'] : 1)));
		$amount = isset($body['amount']) ? (float)$body['amount'] : 0;
		$reason = isset($body['reason']) ? trim($body['reason']) : '';
		if (!$product_name_id || $purchase_no === '') {
			$this->_json(array('success' => false, 'message' => 'product_name_id and purchase_no required'), 422);
		}
		$exists = $this->db->get_where('return_products', array(
			'purchase_no' => $purchase_no,
			'product_name_id' => $product_name_id,
			'status' => 0,
		))->row_array();
		if ($exists) $this->_json(array('success' => false, 'message' => 'Return request already submitted'), 409);

		$this->db->insert('return_products', array(
			'product_name_id' => $product_name_id,
			'purchase_no' => $purchase_no,
			'return_product_quantity' => $qty,
			'amount' => $amount,
			'user_id' => $this->current_user['user_id'],
			'reason' => $reason,
			'status' => 0,
		));
		$this->_json(array('success' => true, 'id' => $this->db->insert_id()));
	}

	public function decide_return()
	{
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : (isset($body['return_product_id']) ? $body['return_product_id'] : 0));
		$approve = !empty($body['approve']);
		$row = $this->db->get_where('return_products', array('return_product_id' => $id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);

		if (!$approve) {
			// CI rejects by deleting the request row
			$this->db->where('return_product_id', $id)->delete('return_products');
			$this->_json(array('success' => true, 'message' => 'Rejected'));
		}

		$this->db->where('return_product_id', $id)->update('return_products', array('status' => 1));

		$qty = (int)$row['return_product_quantity'];
		$deleted = 0;
		for ($i = 0; $i < $qty; $i++) {
			$this->db->limit(1);
			$product = $this->db->get_where('products', array(
				'product_name_id' => $row['product_name_id'],
				'purchase_no' => $row['purchase_no'],
				'consume' => 0,
			))->row_array();
			if (!$product) break;
			$this->db->where('product_id', $product['product_id'])->delete('products');
			$deleted++;
		}
		// Petty-cash side-effect stays in CI Inventory::return_request_update for full parity
		$this->_json(array('success' => true, 'message' => 'Approved', 'deleted' => $deleted));
	}

	// ─── QR ─────────────────────────────────────────────────

	public function qr_list()
	{
		if (!$this->db->table_exists('inventory_qr')) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$this->db->order_by('id', 'DESC');
		$this->db->limit(200);
		$this->_json(array('success' => true, 'data' => $this->db->get('inventory_qr')->result_array()));
	}

	public function generate_qr()
	{
		$body = $this->_body();
		$count = max(1, min(100, (int)(isset($body['count']) ? $body['count'] : 1)));
		$created = array();
		for ($i = 0; $i < $count; $i++) {
			$code = 'inv_qr-' . time() . '-' . mt_rand(1000, 9999) . '-' . $i;
			if ($this->db->table_exists('inventory_qr')) {
				$this->db->insert('inventory_qr', array(
					'qr_code' => $code,
					'created_by' => $this->current_user['user_id'],
					'created_at' => date('Y-m-d H:i:s'),
					'used' => 0,
				));
			}
			$created[] = $code;
		}
		$this->_json(array('success' => true, 'data' => $created));
	}

	// ─── Rules ──────────────────────────────────────────────

	public function rules()
	{
		$out = array(
			'expense_category' => $this->db->table_exists('default_expense_category_inventory')
				? $this->db->get('default_expense_category_inventory')->result_array() : array(),
			'return_category' => $this->db->table_exists('default_return_category_inventory')
				? $this->db->get('default_return_category_inventory')->result_array() : array(),
			'room_rules' => $this->db->table_exists('default_room_rules')
				? $this->db->get('default_room_rules')->result_array() : array(),
			'expense_categories' => $this->db->get_where('expense_category', 'sub_of IS NULL')->result_array(),
		);
		$this->_json(array('success' => true, 'data' => $out));
	}

	public function save_rules()
	{
		$body = $this->_body();
		if (isset($body['expense_category_id']) && $this->db->table_exists('default_expense_category_inventory')) {
			$this->db->truncate('default_expense_category_inventory');
			$this->db->insert('default_expense_category_inventory', array(
				'expense_category_id' => (int)$body['expense_category_id'],
			));
		}
		if (isset($body['return_category_id']) && $this->db->table_exists('default_return_category_inventory')) {
			$this->db->truncate('default_return_category_inventory');
			$this->db->insert('default_return_category_inventory', array(
				'expense_category_id' => (int)$body['return_category_id'],
			));
		}
		$this->_json(array('success' => true));
	}

	private function _access_flag($key)
	{
		if ($this->_is_admin()) return true;
		$row = $this->_access();
		return $row && !empty($row[$key]);
	}

	/** Product side-panel actions always require their own explicit permission. */
	private function _can_inventory_product_action($key)
	{
		if ($this->_is_admin()) return true;
		$row = $this->_access();
		return $row && !empty($row[$key]);
	}

	private function _require_inventory_product_action($key, $label)
	{
		if (!$this->_can_inventory_product_action($key)) {
			$this->_json(array('success' => false, 'message' => $label . ' permission is required'), 403);
		}
	}

	/**
	 * Inventory rail tab permissions — mirrors legacy sidebar.php inventory submenus.
	 * GET inventoryapi/meta
	 */
	public function meta()
	{
		$admin = $this->_is_admin();
		$flag = function ($key) use ($admin) {
			return $admin || $this->_access_flag($key);
		};
		$permissions = array(
			'is_admin' => $admin,
			'inventory' => $admin || $this->_can_inventory(),
			'board' => $admin || $this->_can_inventory(),
			'products' => $flag('add_product') || $flag('all_product'),
			'names' => $flag('manage_product_names') || $flag('manage_document_names'),
			'rooms' => $flag('add_room') || $flag('all_room') || $flag('add_subroom') || $flag('all_subroom'),
			'vendors' => $flag('add_vendor') || $flag('manage_vendor'),
			'requests' => $flag('add_purchase_request') || $flag('all_purchase_request'),
			'quotes' => $flag('add_qoutation') || $flag('approve_qoutation') || $flag('all_purchase_request'),
			'orders' => $flag('purchase_orders'),
			'payments' => $flag('purchase_orders'),
			'gate' => $flag('grn_gate_approval'),
			'grn' => $flag('grn_approval') || $flag('manage_grn'),
			'issue' => $flag('add_product_issue_request') || $flag('all_product_issue_request'),
			'gin' => $flag('manage_gin'),
			'move' => $flag('all_product') || $flag('manage_grn'),
			'edit_item' => $this->_can_inventory_product_action('inventory_edit_item'),
			'move_item' => $this->_can_inventory_product_action('inventory_move_item'),
			'consume_item' => $this->_can_inventory_product_action('inventory_consume_item'),
			'view_move_history' => $this->_can_inventory_product_action('inventory_view_move_history'),
			'view_consume_history' => $this->_can_inventory_product_action('inventory_view_consume_history'),
			'returns' => $flag('product_return_request') || $flag('approve_product_return_request') || $flag('grn_approval'),
			'qr' => $flag('generate_qrs'),
			// Inventory expense/category rules live under Admin Rules in legacy.
			'rules' => $admin,
		);
		$this->_json(array(
			'success' => true,
			'permissions' => $permissions,
		));
	}

	public function campuses()
	{
		$ids = $this->_inventory_campus_ids();
		$this->db->from('campuses');
		$this->db->where('status', 1);
		if (!$this->_is_admin() && count($ids)) {
			$this->db->where_in('campus_id', $ids);
		} elseif (!$this->_is_admin()) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$this->db->order_by('campus_name', 'ASC');
		$this->_json(array('success' => true, 'data' => $this->db->get()->result_array()));
	}

	/**
	 * Action dashboard — everything that needs attention in one payload.
	 * GET inventoryapi/dashboard?campus_id=
	 */
	public function dashboard()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$limit = 8;

		// Pending PR approval (open, not final)
		$this->db->select('purchase_requests.purchase_request_id, purchase_requests.purchase_no, purchase_requests.title, purchase_requests.product_quantity, purchase_requests.status, campuses.campus_name, product_names.product_name, rooms.room_name');
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->where(array('purchase_requests.final' => 0, 'purchase_requests.status' => 0));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->order_by('purchase_requests.purchase_request_id', 'DESC');
		$this->db->limit($limit);
		$pending_prs = $this->db->get()->result_array();

		$this->db->from('purchase_requests');
		$this->db->where(array('final' => 0, 'status' => 0));
		$this->_apply_campus_filter('campus_id', $campus_id, true);
		$pending_pr_count = $this->db->count_all_results();

		// Ready for quotes / finalise (approved, not final)
		$this->db->select('purchase_requests.purchase_no, purchase_requests.title, campuses.campus_name, COUNT(*) as line_count,
			SUM(CASE WHEN purchase_request_prices.approve = 1 THEN 1 ELSE 0 END) as approved_quotes', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('purchase_request_prices', 'purchase_request_prices.purchase_request_id = purchase_requests.purchase_request_id', 'left');
		$this->db->where(array('purchase_requests.final' => 0, 'purchase_requests.status' => 1));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->group_by('purchase_requests.purchase_no');
		$this->db->order_by('purchase_requests.purchase_no', 'DESC');
		$this->db->limit($limit);
		$quote_prs = $this->db->get()->result_array();

		$this->db->from('purchase_requests');
		$this->db->where(array('final' => 0, 'status' => 1));
		$this->_apply_campus_filter('campus_id', $campus_id, true);
		$this->db->select('purchase_no');
		$this->db->group_by('purchase_no');
		$quote_pr_count = count($this->db->get()->result_array());

		// Finalized POs still missing payment agreement (any line purchased=0)
		$this->db->select('purchase_requests.purchase_no, purchase_requests.title, campuses.campus_name,
			COUNT(*) as line_count,
			SUM(purchase_requests.product_quantity * IFNULL(purchase_requests.purchase_price,0)) as total_amount', false);
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->where(array(
			'purchase_requests.final' => 1,
			'purchase_requests.purchased' => 0,
			'purchase_requests.status' => 1,
		));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->group_by('purchase_requests.purchase_no');
		$this->db->order_by('purchase_requests.purchase_no', 'DESC');
		$this->db->limit($limit);
		$agreement_pending = $this->db->get()->result_array();
		foreach ($agreement_pending as &$ap) {
			$ap['kind'] = 'agreement_pending';
			$ap['id'] = 'agree-' . $ap['purchase_no'];
		}
		unset($ap);

		$this->db->from('purchase_requests');
		$this->db->where(array('final' => 1, 'purchased' => 0, 'status' => 1));
		$this->_apply_campus_filter('campus_id', $campus_id, true);
		$this->db->select('purchase_no');
		$this->db->group_by('purchase_no');
		$agreement_pending_count = count($this->db->get()->result_array());

		// Unpaid installments (agreement already created)
		$this->db->select('payment_aggrements.*, payment_aggrements.payment_aggrement_id AS id, payment_aggrements.date AS due_date, vendors.name AS vendor_name,
			(SELECT pr.title FROM purchase_requests pr WHERE pr.purchase_no = payment_aggrements.purchase_no LIMIT 1) AS title', false);
		$this->db->from('payment_aggrements');
		$this->db->join('vendors', 'vendors.id = payment_aggrements.vendor_id', 'left');
		$this->db->where('payment_aggrements.paid', 0);
		$this->db->order_by('payment_aggrements.date', 'ASC');
		$this->db->limit($limit);
		$installments = $this->db->get()->result_array();
		foreach ($installments as &$inst) {
			$inst['kind'] = 'installment';
		}
		unset($inst);
		$installment_count = $this->db->where('paid', 0)->count_all_results('payment_aggrements');

		// Agreement-pending first, then unpaid installments (cap list for dashboard)
		$payments = array_slice(array_merge($agreement_pending, $installments), 0, $limit);
		$payment_count = $agreement_pending_count + $installment_count;

		// Gate
		$this->db->select('purchase_requests.purchase_request_id, purchase_requests.purchase_no, purchase_requests.title, purchase_requests.product_quantity, campuses.campus_name, product_names.product_name');
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->where(array('purchase_requests.purchased' => 1, 'purchase_requests.gate_approval' => 0));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->order_by('purchase_requests.purchase_request_id', 'DESC');
		$this->db->limit($limit);
		$gate = $this->db->get()->result_array();

		$this->db->from('purchase_requests');
		$this->db->where(array('purchased' => 1, 'gate_approval' => 0));
		$this->_apply_campus_filter('campus_id', $campus_id, true);
		$gate_count = $this->db->count_all_results();

		// GRN stock entry
		$this->db->select('purchase_requests.purchase_request_id, purchase_requests.purchase_no, purchase_requests.title, purchase_requests.product_quantity, campuses.campus_name, product_names.product_name, rooms.room_name');
		$this->db->from('purchase_requests');
		$this->db->join('campuses', 'campuses.campus_id = purchase_requests.campus_id', 'left');
		$this->db->join('product_names', 'product_names.product_name_id = purchase_requests.product_name_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = purchase_requests.room_id', 'left');
		$this->db->where(array('purchase_requests.purchased' => 1, 'purchase_requests.gate_approval' => 1, 'purchase_requests.approval' => 0));
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$this->db->order_by('purchase_requests.purchase_request_id', 'DESC');
		$this->db->limit($limit);
		$grn = $this->db->get()->result_array();

		$this->db->from('purchase_requests');
		$this->db->where(array('purchased' => 1, 'gate_approval' => 1, 'approval' => 0));
		$this->_apply_campus_filter('campus_id', $campus_id, true);
		$grn_count = $this->db->count_all_results();

		$issues_pending = array();
		$issues_pending_count = 0;
		$gin_queue = array();
		$gin_count = 0;
		$issue_grn_queue = array();
		$issue_grn_count = 0;
		if ($this->db->table_exists('require_product_requests')) {
			$this->db->select('require_product_requests.*, require_product_requests.require_product_request_id AS id, campuses.campus_name, product_names.product_name', false);
			$this->db->from('require_product_requests');
			$this->db->join('campuses', 'campuses.campus_id = require_product_requests.campus_id', 'left');
			$this->db->join('product_names', 'product_names.product_name_id = require_product_requests.product_name_id', 'left');
			$this->db->where(array('require_product_requests.status' => 0, 'require_product_requests.gin' => 0));
			$this->_apply_campus_filter('require_product_requests.campus_id', $campus_id);
			$this->db->order_by('require_product_requests.require_product_request_id', 'DESC');
			$this->db->limit($limit);
			$issues_pending = $this->db->get()->result_array();

			$this->db->from('require_product_requests');
			$this->db->where(array('status' => 0, 'gin' => 0));
			$this->_apply_campus_filter('campus_id', $campus_id);
			$issues_pending_count = $this->db->count_all_results();

			$this->db->select('require_product_requests.*, require_product_requests.require_product_request_id AS id, campuses.campus_name, product_names.product_name', false);
			$this->db->from('require_product_requests');
			$this->db->join('campuses', 'campuses.campus_id = require_product_requests.campus_id', 'left');
			$this->db->join('product_names', 'product_names.product_name_id = require_product_requests.product_name_id', 'left');
			$this->db->where(array('require_product_requests.status' => 1, 'require_product_requests.gin' => 0));
			$this->_apply_campus_filter('require_product_requests.campus_id', $campus_id);
			$this->db->order_by('require_product_requests.require_product_request_id', 'DESC');
			$this->db->limit($limit);
			$gin_queue = $this->db->get()->result_array();

			$this->db->from('require_product_requests');
			$this->db->where(array('status' => 1, 'gin' => 0));
			$this->_apply_campus_filter('campus_id', $campus_id);
			$gin_count = $this->db->count_all_results();

			$this->db->select('require_product_requests.*, require_product_requests.require_product_request_id AS id, campuses.campus_name, product_names.product_name', false);
			$this->db->from('require_product_requests');
			$this->db->join('campuses', 'campuses.campus_id = require_product_requests.campus_id', 'left');
			$this->db->join('product_names', 'product_names.product_name_id = require_product_requests.product_name_id', 'left');
			$this->db->where(array('require_product_requests.gin' => 1, 'require_product_requests.grn' => 0));
			$this->_apply_campus_filter('require_product_requests.campus_id', $campus_id);
			$this->db->order_by('require_product_requests.require_product_request_id', 'DESC');
			$this->db->limit($limit);
			$issue_grn_queue = $this->db->get()->result_array();

			$this->db->from('require_product_requests');
			$this->db->where(array('gin' => 1, 'grn' => 0));
			$this->_apply_campus_filter('campus_id', $campus_id);
			$issue_grn_count = $this->db->count_all_results();
		}

		$returns = array();
		$returns_count = 0;
		if ($this->db->table_exists('return_products')) {
			$this->db->select('return_products.*, return_products.return_product_id AS id, return_products.return_product_quantity AS quantity, product_names.product_name', false);
			$this->db->from('return_products');
			$this->db->join('product_names', 'product_names.product_name_id = return_products.product_name_id', 'left');
			$this->db->where('return_products.status', 0);
			$this->db->order_by('return_products.return_product_id', 'DESC');
			$this->db->limit($limit);
			$returns = $this->db->get()->result_array();
			$returns_count = $this->db->where('status', 0)->count_all_results('return_products');
		}

		$total_actions = $pending_pr_count + $quote_pr_count + $payment_count + $gate_count + $grn_count
			+ $issues_pending_count + $gin_count + $issue_grn_count + $returns_count;

		$stats = $this->_inventory_stats($campus_id);

		$this->_json(array(
			'success' => true,
			'data' => array(
				'total_actions' => $total_actions,
				'stats' => $stats,
				'counts' => array(
					'pending_prs' => $pending_pr_count,
					'quotes' => $quote_pr_count,
					'payments' => $payment_count,
					'gate' => $gate_count,
					'grn' => $grn_count,
					'issues' => $issues_pending_count,
					'gin' => $gin_count,
					'issue_grn' => $issue_grn_count,
					'returns' => $returns_count,
				),
				'pending_prs' => $pending_prs,
				'quotes' => $quote_prs,
				'payments' => $payments,
				'gate' => $gate,
				'grn' => $grn,
				'issues' => $issues_pending,
				'gin_queue' => $gin_queue,
				'issue_grn' => $issue_grn_queue,
				'returns' => $returns,
			),
		));
	}

	/**
	 * Inventory KPIs for dashboard (campus-scoped when provided).
	 */
	private function _inventory_stats($campus_id = 0)
	{
		$campus_id = (int)$campus_id;
		$stats = array(
			'total_items' => 0,
			'saleable' => 0,
			'consumable' => 0,
			'returnable' => 0,
			'stock_value' => 0,
			'purchase_total' => 0,
			'sales_total' => 0,
			'sold_units' => 0,
			'consumed_units' => 0,
			'unpaid_amount' => 0,
			'paid_amount' => 0,
		);

		// In-stock units (available)
		$this->db->select("COUNT(*) AS total_items,
			SUM(CASE WHEN saleable = 1 THEN 1 ELSE 0 END) AS saleable,
			SUM(CASE WHEN consumeable = 1 THEN 1 ELSE 0 END) AS consumable,
			SUM(CASE WHEN returnable = 1 THEN 1 ELSE 0 END) AS returnable,
			SUM(IFNULL(estimated_price, 0)) AS stock_value", false);
		$this->db->from('products');
		$this->db->where(array('sold' => 0, 'consume' => 0));
		if ($this->db->field_exists('status', 'products')) {
			$this->db->where('status', 1);
		}
		$this->_apply_campus_filter('campus_id', $campus_id);
		$row = $this->db->get()->row_array();
		if ($row) {
			$stats['total_items'] = (int)$row['total_items'];
			$stats['saleable'] = (int)$row['saleable'];
			$stats['consumable'] = (int)$row['consumable'];
			$stats['returnable'] = (int)$row['returnable'];
			$stats['stock_value'] = (float)$row['stock_value'];
		}

		// Sold units + sales amount
		$this->db->select("COUNT(*) AS sold_units, SUM(IFNULL(CAST(sold_amount AS DECIMAL(14,2)), 0)) AS sales_total", false);
		$this->db->from('products');
		$this->db->where('sold', 1);
		$this->_apply_campus_filter('campus_id', $campus_id);
		$sold = $this->db->get()->row_array();
		if ($sold) {
			$stats['sold_units'] = (int)$sold['sold_units'];
			$stats['sales_total'] = (float)$sold['sales_total'];
		}

		// Consumed units
		$this->db->from('products');
		$this->db->where('consume', 1);
		$this->_apply_campus_filter('campus_id', $campus_id);
		$stats['consumed_units'] = (int)$this->db->count_all_results();

		// Purchase total from finalized PO lines (qty × purchase_price)
		$this->db->select('SUM(purchase_requests.product_quantity * IFNULL(purchase_requests.purchase_price, 0)) AS purchase_total', false);
		$this->db->from('purchase_requests');
		$this->db->where('purchase_requests.final', 1);
		$this->_apply_campus_filter('purchase_requests.campus_id', $campus_id, true);
		$pr = $this->db->get()->row_array();
		if ($pr) $stats['purchase_total'] = (float)$pr['purchase_total'];

		// Payment agreement paid / unpaid totals (scoped by PR campus)
		if ($this->db->table_exists('payment_aggrements')) {
			$this->db->select("SUM(CASE WHEN pa.paid = 1 THEN pa.amount ELSE 0 END) AS paid_amount,
				SUM(CASE WHEN pa.paid = 0 THEN pa.amount ELSE 0 END) AS unpaid_amount", false);
			$this->db->from('payment_aggrements pa');
			$campus_sql = $this->_campus_sql_in('pr.campus_id', $campus_id, true);
			if ($campus_sql !== '') {
				$this->db->where("pa.purchase_no IN (
					SELECT DISTINCT pr.purchase_no FROM purchase_requests pr WHERE 1=1
					" . $campus_sql . "
				)", null, false);
			}
			$pay = $this->db->get()->row_array();
			if ($pay) {
				$stats['paid_amount'] = (float)$pay['paid_amount'];
				$stats['unpaid_amount'] = (float)$pay['unpaid_amount'];
			}
		}

		return $stats;
	}

	/** Build SQL fragment: AND column IN (...) for campus access, or AND column = N */
	private function _campus_sql_in($column, $campus_id = 0, $use_pr = false)
	{
		$campus_id = (int)$campus_id;
		if ($campus_id > 0) {
			return ' AND ' . $column . ' = ' . $campus_id;
		}
		if ($this->_is_admin()) return '';
		$allowed = $use_pr ? $this->_pr_campus_ids() : $this->_inventory_campus_ids();
		if (!count($allowed)) return ' AND 1=0';
		$ids = array();
		foreach ($allowed as $id) $ids[] = (int)$id;
		return ' AND ' . $column . ' IN (' . implode(',', $ids) . ')';
	}
}
