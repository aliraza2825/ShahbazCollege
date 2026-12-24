<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Modern POS JSON API for React frontend (pos subdomain)
 * Base: /index.php/posapi/{method}
 */
class Posapi extends CI_Controller {

	private $current_user = null;

	public function __construct()
	{
		parent::__construct();
		$this->_ensure_local_timezone();
		$this->_cors();

		if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
			http_response_code(204);
			exit;
		}

		$method = $this->router->method;
		$public = array('login', 'ping', 'forgot_password', 'reset_password_check', 'reset_password');
		if (!in_array($method, $public)) {
			$this->current_user = $this->_auth_user();
			if (!$this->current_user) {
				$this->_json(array('success' => false, 'message' => 'Unauthorized'), 401);
			}
		}
	}

	private function _ensure_low_stock_alert_column()
	{
		if ($this->db->table_exists('product_names')
			&& !$this->db->field_exists('low_stock_alert_qty', 'product_names')) {
			$this->db->query(
				"ALTER TABLE `product_names`
				 ADD `low_stock_alert_qty` INT NOT NULL DEFAULT 0"
			);
		}
	}

	private function _ensure_pos_campus_settings_table()
	{
		if (!$this->db->table_exists('pos_campus_settings')) {
			$this->db->query(
				"CREATE TABLE IF NOT EXISTS `pos_campus_settings` (
					`campus_id` INT(11) NOT NULL,
					`max_discount_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
					`updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
					PRIMARY KEY (`campus_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
			);
		}
	}

	private function _max_discount_percent($campus_id)
	{
		$this->_ensure_pos_campus_settings_table();
		$campus_id = (int)$campus_id;
		if ($campus_id <= 0) return 0.0;
		$row = $this->db->get_where('pos_campus_settings', array('campus_id' => $campus_id))->row_array();
		if (!$row) return 0.0;
		return max(0, min(100, (float)$row['max_discount_percent']));
	}

	private function _save_max_discount_percent($campus_id, $percent)
	{
		$this->_ensure_pos_campus_settings_table();
		$campus_id = (int)$campus_id;
		$percent = max(0, min(100, round((float)$percent, 2)));
		$exists = $this->db->get_where('pos_campus_settings', array('campus_id' => $campus_id))->row_array();
		if ($exists) {
			$this->db->where('campus_id', $campus_id)->update('pos_campus_settings', array(
				'max_discount_percent' => $percent,
			));
		} else {
			$this->db->insert('pos_campus_settings', array(
				'campus_id' => $campus_id,
				'max_discount_percent' => $percent,
			));
		}
		return $percent;
	}

	private function _product_sale_amount($product_name_id, $campus_id = 0)
	{
		$product_name_id = (int)$product_name_id;
		if (!$product_name_id) return 0.0;
		$this->db->select('MIN(sale_amount) as sale_amount', false);
		$this->db->from('products');
		$this->db->where('product_name_id', $product_name_id);
		$this->db->where(array(
			'saleable' => 1,
			'sold' => 0,
			'consume' => 0,
			'status' => 1,
		));
		if ((int)$campus_id > 0) {
			$this->db->where('campus_id', (int)$campus_id);
		}
		$row = $this->db->get()->row_array();
		return $row ? (float)$row['sale_amount'] : 0.0;
	}

	private function _bundle_retail_total($items, $campus_id = 0)
	{
		$sum = 0.0;
		if (!is_array($items)) return $sum;
		foreach ($items as $item) {
			$pid = (int)(isset($item['product_name_id']) ? $item['product_name_id'] : 0);
			$qty = isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1;
			$sum += $this->_product_sale_amount($pid, $campus_id) * $qty;
		}
		return round($sum, 2);
	}

	private function _discount_percent_from_prices($retail, $sale_price)
	{
		$retail = (float)$retail;
		$sale_price = (float)$sale_price;
		if ($retail <= 0) return 0.0;
		if ($sale_price >= $retail) return 0.0;
		return round((($retail - $sale_price) / $retail) * 100, 2);
	}

	private function _validate_bundle_discount($items, $price, $campus_id)
	{
		$retail = $this->_bundle_retail_total($items, $campus_id);
		$price = (float)$price;
		if ($retail <= 0) return array('ok' => true, 'retail' => $retail);
		if ($price > $retail + 0.009) {
			return array(
				'ok' => false,
				'message' => 'Bundle price cannot exceed items total (' . number_format($retail, 0) . ')',
				'retail' => $retail,
			);
		}
		$max = $this->_max_discount_percent($campus_id);
		$pct = $this->_discount_percent_from_prices($retail, $price);
		if ($pct > $max + 0.009) {
			$min_price = round($retail * (1 - ($max / 100)), 2);
			return array(
				'ok' => false,
				'message' => 'Bundle discount ' . number_format($pct, 1) . '% exceeds max ' . number_format($max, 1) . '% (min price ' . number_format($min_price, 0) . ')',
				'retail' => $retail,
				'discount_percent' => $pct,
				'max_discount_percent' => $max,
			);
		}
		return array('ok' => true, 'retail' => $retail, 'discount_percent' => $pct, 'max_discount_percent' => $max);
	}

	private function _apply_line_discounts(&$quoted, $input_lines, $campus_id)
	{
		$max = $this->_max_discount_percent($campus_id);
		$by_key = array();
		foreach ($input_lines as $line) {
			$type = isset($line['type']) ? $line['type'] : 'item';
			$ref = (int)(isset($line['ref_id']) ? $line['ref_id'] : 0);
			$key = $type . '-' . $ref;
			$pct = isset($line['discount_percent']) ? (float)$line['discount_percent'] : 0;
			$by_key[$key] = max(0, min($max, $pct));
		}

		$subtotal = 0.0;
		$discount_total = 0.0;
		foreach ($quoted['lines'] as &$line) {
			$key = $line['type'] . '-' . $line['ref_id'];
			$pct = isset($by_key[$key]) ? $by_key[$key] : 0;
			$base = (float)$line['line_total'];
			$off = round($base * ($pct / 100), 2);
			$line['discount_percent'] = $pct;
			$line['discount_amount'] = $off;
			$line['line_total'] = round(max(0, $base - $off), 2);
			$line['unit_price'] = $line['quantity'] > 0
				? round($line['line_total'] / (int)$line['quantity'], 2)
				: $line['unit_price'];
			$subtotal += $base;
			$discount_total += $off;
		}
		unset($line);

		$quoted['subtotal'] = round($subtotal, 2);
		$quoted['discount'] = round($discount_total, 2);
		$quoted['total'] = round($subtotal - $discount_total, 2);
		$quoted['max_discount_percent'] = $max;
		return $quoted;
	}

	private function _cors()
	{
		$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '*';
		$allowed = array(
			'http://localhost:5173',
			'http://localhost:4173',
			'http://127.0.0.1:5173',
			'http://3.6.136.4',
			'https://pos.shahbazcollegeofpharmacy.edu.pk',
			'http://pos.shahbazcollegeofpharmacy.edu.pk',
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
		if (is_array($json) && count($json)) {
			return $json;
		}
		return $this->input->post() ? $this->input->post() : array();
	}

	private function _token_from_request()
	{
		$header = isset($_SERVER['HTTP_X_POS_TOKEN']) ? $_SERVER['HTTP_X_POS_TOKEN'] : '';
		if ($header === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
			if (preg_match('/Bearer\\s+(\\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
				$header = $m[1];
			}
		}
		if ($header === '') {
			$header = $this->input->get_request_header('X-Pos-Token', TRUE);
		}
		return $header;
	}

	private function _auth_user()
	{
		return pos_api_auth_user($this->db, $this->input);
	}

	private function _is_admin($user = null)
	{
		$user = $user ? $user : $this->current_user;
		return $user && isset($user['role']) && $user['role'] === 'Admin';
	}

	/** New SPA login: any active staff; portal choice depends on where they sign in. */
	private function _can_app_login($user)
	{
		return is_array($user) && isset($user['status']) && $user['status'] === '1';
	}

	private function _pos_access_row($user = null)
	{
		$user = $user ? $user : $this->current_user;
		if (!$user) return null;
		// CodeIgniter Access module (`access` table) — not React-side table
		return $this->db->get_where('access', array('user_id' => $user['user_id']))->row_array();
	}

	private function _any_access_flag($row, $keys)
	{
		if (!$row) return false;
		foreach ($keys as $k) {
			if (!empty($row[$k])) return true;
		}
		return false;
	}

	private function _access_perm($key, $user = null)
	{
		$user = $user ? $user : $this->current_user;
		if ($this->_is_admin($user)) return true;
		$row = $this->_pos_access_row($user);
		return $row && !empty($row[$key]);
	}

	/** Student action buttons in Any Query / student detail popup (legacy anyquery_student.php). */
	private function _student_action_permissions($user = null)
	{
		$user = $user ? $user : $this->current_user;
		$is_admin = $this->_is_admin($user);
		return array(
			'is_admin' => $is_admin,
			'student_sidebar' => $is_admin || $this->_access_perm('student_sidebar', $user),
			'student_add' => $is_admin || $this->_access_perm('student_add', $user),
			'student_all' => $is_admin || $this->_access_perm('student_all', $user),
			'student_edit' => $is_admin || $this->_access_perm('student_edit', $user),
			'student_upload_documents' => $is_admin || $this->_access_perm('student_upload_documents', $user),
			'student_payments' => $is_admin || $this->_access_perm('student_payments', $user),
			'student_payment_reset' => $is_admin || $this->_access_perm('student_payment_reset', $user),
			'student_payment_edit' => $is_admin || $this->_access_perm('student_payment_edit', $user),
			'can_student_struckof' => $is_admin || $this->_access_perm('can_student_struckof', $user),
			'student_issue_refund' => $is_admin || $this->_access_perm('student_issue_refund', $user),
			'council_list_report' => $is_admin || $this->_access_perm('council_list_report', $user),
			'extra_fee_access' => $is_admin || $this->_access_perm('extra_fee_access', $user),
			'fee_by_bank' => $is_admin || $this->_access_perm('fee_by_bank', $user),
			'fee_by_cash' => $is_admin || $this->_access_perm('fee_by_cash', $user),
			'fee_by_paypro' => $is_admin || $this->_access_perm('fee_by_paypro', $user),
			'fee_by_hbl' => $is_admin || $this->_access_perm('fee_by_hbl', $user),
			'fine_remove' => $is_admin || $this->_access_perm('fine_remove', $user) || $this->_access_perm('remove_fine', $user),
			'remove_fine' => $is_admin || $this->_access_perm('remove_fine', $user) || $this->_access_perm('fine_remove', $user),
			'change_exam_no_in_payments' => $is_admin || $this->_access_perm('change_exam_no_in_payments', $user),
		);
	}

	private function _user_has_incentive_portal($user)
	{
		if (!$user || empty($user['user_id'])) return false;
		$row = $this->_pos_access_row($user);
		if ($this->_any_access_flag($row, array('all_users_recovery'))) {
			return true;
		}
		if (empty($user['designation_id'])) return false;
		$desigs = array();
		foreach (explode(',', (string)$user['designation_id']) as $id) {
			$id = (int)trim($id);
			if ($id > 0) $desigs[] = $id;
		}
		if (!count($desigs)) return false;
		$has_recovery_portal = $this->_any_access_flag($row, array('recovery_portal'));
		foreach ($desigs as $desig) {
			$admission = $this->db->query(
				'SELECT incentive_id FROM admission_management_incentives WHERE FIND_IN_SET(?, designation_id) LIMIT 1',
				array($desig)
			)->row_array();
			if ($admission) return true;
			if ($has_recovery_portal) {
				$recovery = $this->db->query(
					'SELECT recovery_management_id FROM recovery_management WHERE FIND_IN_SET(?, designation_id) LIMIT 1',
					array($desig)
				)->row_array();
				if ($recovery) return true;
			}
		}
		return false;
	}

	/** Legacy sidebar module visibility — keys match React MODULE_NAV ids. */
	private function _module_permissions($user, $row, $is_admin)
	{
		$ids = array(
			'dashboard', 'pos', 'students', 'struck-off-management', 'online-applications', 'hr', 'classes',
			'courses-management', 'course-sessions', 'schedule-management', 'papers-results',
			'councils', 'reports', 'punjab-council', 'council-list', 'accounts', 'fees',
			'expenses', 'tax', 'inventory', 'construction', 'incentive', 'complaints',
			'chats', 'reminders', 'rules', 'website', 'mobile-app', 'setup', 'access', 'campuses', 'documents',
		);
		if ($is_admin) {
			$out = array();
			foreach ($ids as $id) {
				$out[$id] = true;
			}
			return $out;
		}
		if (!$row) $row = array();

		$accounts_keys = array(
			'accounts_sidebar', 'account_details', 'campus_petty_cash',
			'chart_of_accounts', 'profit_distribution', 'advance_system',
			'loan_approval_accounts', 'dailyclosing', 'dailybankclosing',
			'closing_reconcile', 'misc_income', 'bank_reconciliation',
			'how_to_use', 'view_campus_closings',
		);

		return array(
			'dashboard' => true,
			'pos' => !empty($row['pos']),
			'students' => $this->_any_access_flag($row, array('student_sidebar', 'student_add', 'student_all', 'admission_process_access')),
			'struck-off-management' => !empty($row['can_student_struckof']) || !empty($row['struckoff_management_access']) || !empty($row['struckoff_management_pending']) || !empty($row['struckoff_management_batches']),
			'online-applications' => !empty($row['online_application_access']),
			// Legacy always shows Loans + My Attendence for every staff user;
			// finer HR tabs are gated in Hrapi::meta / Sidebar.
			'hr' => true,
			'classes' => $this->_any_access_flag($row, array('class_sidebar', 'class_add', 'class_all')),
			'courses-management' => $this->_any_access_flag($row, array('course_management_access', 'test_engine_sidebar')),
			'course-sessions' => false,
			'schedule-management' => $this->_any_access_flag($row, array('schedule_management_sidebar', 'syllabus_sidebar', 'timetable_sidebar')),
			'papers-results' => !empty($row['papers_results_sidebar']),
			'councils' => !empty($row['council_report']),
			'reports' => !empty($row['reports_sidebar']),
			'punjab-council' => !empty($row['punjab_pharmacy_council_access']),
			'council-list' => !empty($row['council_list_sidebar']),
			'accounts' => $this->_any_access_flag($row, $accounts_keys),
			'fees' => !empty($row['fee_due_sidebar']),
			'expenses' => (!empty($row['expense_sidebar']) || !empty($row['expense_verify_report'])),
			'tax' => false,
			'inventory' => !empty($row['inventory']),
			'construction' => $this->_any_access_flag($row, array('construction_sidebar', 'construction_site_expense', 'construction_projects')),
			'incentive' => $this->_any_access_flag($row, array('all_users_recovery'))
				|| $this->_user_has_incentive_portal($user),
			'complaints' => false,
			'chats' => false,
			'reminders' => !empty($row['reminders_sidebar']),
			// Legacy: Rules menu is Admin-sidebar only (staff branch has no Rules).
			'rules' => false,
			'website' => $this->_any_access_flag($row, array('event_images', 'slider_images', 'news_updates')),
			'mobile-app' => false,
			'setup' => !empty($row['sms']),
			'access' => false,
			'campuses' => !empty($row['campuses']),
			// download_documents is a separate legacy menu — not Documents tabs.
			'documents' => $this->_any_access_flag($row, array('documents_access', 'documents_diploma', 'documents_students')),
		);
	}

	/**
	 * Resolved POS permissions from CI Access module
	 */
	private function _permissions($user = null)
	{
		$user = $user ? $user : $this->current_user;
		$is_admin = $this->_is_admin($user);
		$row = $this->_pos_access_row($user);

		$campus_ids = array();
		if ($is_admin) {
			$all = $this->db->select('campus_id')->get_where('campuses', array('status' => 1))->result_array();
			foreach ($all as $c) {
				$campus_ids[] = (int)$c['campus_id'];
			}
		} elseif ($row && !empty($row['pos_campuses'])) {
			foreach (explode(',', $row['pos_campuses']) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $campus_ids[] = $id;
			}
		} elseif ($user && !empty($user['campus_id'])) {
			// fallback: home campus only if POS access granted
			if ($row && !empty($row['pos'])) {
				$campus_ids[] = (int)$user['campus_id'];
			}
		}

		$campus_ids = array_values(array_unique($campus_ids));

		$has_pos = $is_admin || ($row && !empty($row['pos']));
		$has_inventory = $is_admin || ($row && !empty($row['inventory']));

		$inventory_campus_ids = array();
		if ($is_admin) {
			$inventory_campus_ids = $campus_ids;
		} elseif ($row && !empty($row['inventory_campuses'])) {
			foreach (explode(',', $row['inventory_campuses']) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $inventory_campus_ids[] = $id;
			}
		} elseif ($has_inventory && $user && !empty($user['campus_id'])) {
			$inventory_campus_ids[] = (int)$user['campus_id'];
		}
		$inventory_campus_ids = array_values(array_unique($inventory_campus_ids));

		return array(
			'is_admin' => $is_admin,
			'campus_ids' => $campus_ids,
			'can_sell' => $has_pos,
			'can_manage_categories' => $is_admin || ($row && !empty($row['pos_manage_categories'])),
			'can_manage_bundles' => $is_admin || ($row && !empty($row['pos_manage_bundles'])),
			'can_view_history' => $is_admin || ($row && !empty($row['pos_view_history'])),
			'can_manage_access' => $is_admin,
			'can_inventory' => $has_inventory,
			'inventory_campus_ids' => $inventory_campus_ids,
			'can_construction' => $is_admin
				|| ($row && (
					!empty($row['construction_sidebar'])
					|| !empty($row['construction_site_expense'])
					|| !empty($row['construction_projects'])
				)),
			'can_verify_construction_expense' => $is_admin
				|| ($row && !empty($row['construction_expense_verify'])),
			'modules' => $this->_module_permissions($user, $row, $is_admin),
			/** Fine-grained Website CMS flags (legacy access checkboxes). */
			'website' => array(
				'event_images' => $is_admin || ($row && !empty($row['event_images'])),
				'slider_images' => $is_admin || ($row && !empty($row['slider_images'])),
				'news_updates' => $is_admin || ($row && !empty($row['news_updates'])),
			),
		);
	}

	private function _require_perm($key)
	{
		$perms = $this->_permissions();
		if (empty($perms[$key])) {
			$this->_json(array('success' => false, 'message' => 'Permission denied'), 403);
		}
		return $perms;
	}

	private function _require_campus_access($campus_id)
	{
		$perms = $this->_permissions();
		$campus_id = (int)$campus_id;
		if ($campus_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Campus required'), 422);
		}
		if ($perms['is_admin']) return $perms;
		if (!in_array($campus_id, $perms['campus_ids'], true)) {
			$this->_json(array('success' => false, 'message' => 'No access to this campus'), 403);
		}
		return $perms;
	}

	private function _user_image_url($user)
	{
		$user_id = isset($user['user_id']) ? (int) $user['user_id'] : 0;
		if ($user_id <= 0 || !$this->db->table_exists('teacher_documents')) {
			return null;
		}

		$rows = $this->db
			->select('image, type')
			->from('teacher_documents')
			->where('teacher_id', $user_id)
			->order_by('id', 'DESC')
			->get()
			->result_array();
		if (!$rows) {
			return null;
		}

		$pick = null;
		foreach ($rows as $row) {
			$image = isset($row['image']) ? trim((string) $row['image']) : '';
			if ($image === '') {
				continue;
			}
			$type = strtolower(trim(isset($row['type']) ? (string) $row['type'] : ''));
			if ($type === 'sign' || $type === 'signature') {
				continue;
			}
			$ext = strtolower(pathinfo($image, PATHINFO_EXTENSION));
			if ($ext !== '' && !in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'), true)) {
				continue;
			}
			$pick = $image;
			break;
		}

		if ($pick === null) {
			return null;
		}

		return rtrim(base_url(), '/') . '/uploads/' . str_replace('%2F', '/', rawurlencode($pick));
	}

	private function _user_payload($user)
	{
		$this->_ensure_pos_closing_campus_column();
		$campus = $this->db->get_where('campuses', array('campus_id' => $user['campus_id']))->row_array();
		$perms = $this->_permissions($user);

		$closing_campus_id = 0;
		if (isset($user['pos_closing_campus_id'])) {
			$closing_campus_id = (int)$user['pos_closing_campus_id'];
		} else {
			$row = $this->db->select('pos_closing_campus_id')->get_where('users', array('user_id' => $user['user_id']))->row_array();
			$closing_campus_id = $row ? (int)$row['pos_closing_campus_id'] : 0;
		}

		$closing_campus = null;
		if ($closing_campus_id > 0) {
			$closing_campus = $this->db->get_where('campuses', array('campus_id' => $closing_campus_id))->row_array();
		}

		return array(
			'user_id' => $user['user_id'],
			'name' => trim($user['first_name'] . ' ' . $user['last_name']),
			'username' => $user['username'],
			'role' => $user['role'],
			'campus_id' => $user['campus_id'],
			'campus_name' => $campus ? $campus['campus_name'] : '',
			'closing_campus_id' => $closing_campus_id > 0 ? $closing_campus_id : null,
			'closing_campus_name' => $closing_campus ? $closing_campus['campus_name'] : '',
			'image_url' => $this->_user_image_url($user),
			'permissions' => $perms,
		);
	}

	private function _ensure_pos_closing_campus_column()
	{
		if (!$this->db->table_exists('users')) {
			return;
		}
		if ($this->db->field_exists('pos_closing_campus_id', 'users')) {
			return;
		}
		$this->db->query("ALTER TABLE `users` ADD `pos_closing_campus_id` INT(11) NULL DEFAULT NULL");
	}

	/** Same campuses as /closing/index for this user — from closing_persons */
	private function _closing_campus_rows($user = null)
	{
		$user = $user ? $user : $this->current_user;
		if (!$user) {
			return array();
		}

		$is_admin = $this->_is_admin($user);
		$access = $this->_pos_access_row($user);
		$view_campus_closings = $access && !empty($access['view_campus_closings']) ? (string)$access['view_campus_closings'] : '0';
		$campus_closing_ids = $access && !empty($access['campus_closing_ids']) ? $access['campus_closing_ids'] : '';

		$this->db->select('campuses.campus_id, campuses.campus_name, campuses.roll_no_code, campuses.status, closing_persons.id as closing_person_id');
		$this->db->from('closing_persons');
		$this->db->join('campuses', 'campuses.campus_id = closing_persons.campus_id', 'inner');
		$this->db->where('campuses.status', 1);

		if ($is_admin) {
			$this->db->where('closing_persons.active_status', 1);
		} elseif ($view_campus_closings === '1' && $campus_closing_ids !== '') {
			$ids = array();
			foreach (explode(',', $campus_closing_ids) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $ids[] = $id;
			}
			if (!count($ids)) {
				return array();
			}
			$this->db->where_in('closing_persons.id', $ids);
		} else {
			// Exact Closing::index rule for normal staff
			$this->db->where('closing_persons.user_id', (int)$user['user_id']);
			$this->db->where('closing_persons.active_status', 1);
		}

		$this->db->group_by('closing_persons.campus_id');
		$this->db->order_by('campuses.campus_name', 'ASC');
		return $this->db->get()->result_array();
	}

	private function _is_allowed_closing_campus($campus_id, $user = null)
	{
		$campus_id = (int)$campus_id;
		if ($campus_id <= 0) {
			return false;
		}
		foreach ($this->_closing_campus_rows($user) as $row) {
			if ((int)$row['campus_id'] === $campus_id) {
				return true;
			}
		}
		return false;
	}

	/** Pakistan local time — MySQL DEFAULT CURRENT_TIMESTAMP uses server UTC otherwise. */
	private function _ensure_local_timezone()
	{
		static $done = false;
		if ($done) {
			return;
		}
		date_default_timezone_set('Asia/Karachi');
		if (isset($this->db)) {
			@$this->db->query("SET time_zone = '+05:00'");
		}
		$done = true;
	}

	private function _local_now()
	{
		$this->_ensure_local_timezone();
		return date('Y-m-d H:i:s');
	}

	public function ping()
	{
		$this->_json(array('success' => true, 'message' => 'POS API OK', 'time' => date('c')));
	}

	public function login()
	{
		$body = $this->_body();
		$username = isset($body['username']) ? trim($body['username']) : '';
		$password = isset($body['password']) ? md5($body['password']) : '';

		$user = $this->db->get_where('users', array(
			'username' => $username,
			'password' => $password,
			'status' => '1'
		))->row_array();

		if (!$user) {
			$this->_json(array('success' => false, 'message' => 'Invalid username or password'), 401);
		}

		if (!$this->_can_app_login($user)) {
			$this->_json(array('success' => false, 'message' => 'Account inactive.'), 403);
		}

		$token = bin2hex(openssl_random_pseudo_bytes(32));
		$expires = date('Y-m-d H:i:s', strtotime('+12 hours'));

		$this->db->where('user_id', $user['user_id']);
		$this->db->delete('pos_api_tokens');

		$this->db->insert('pos_api_tokens', array(
			'user_id' => $user['user_id'],
			'token' => $token,
			'expires_at' => $expires
		));

		$this->_json(array(
			'success' => true,
			'token' => $token,
			'expires_at' => $expires,
			'user' => $this->_user_payload($user),
		));
	}

	/**
	 * Admin-only: mint a POS session token for another active user (Login as).
	 * Does not replace the admin's own token.
	 */
	public function login_as()
	{
		if (!$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'Admin only'), 403);
		}

		$body = $this->_body();
		$user_id = isset($body['user_id']) ? (int)$body['user_id'] : 0;
		if ($user_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'user_id required'), 422);
		}

		$target = $this->db->get_where('users', array(
			'user_id' => $user_id,
			'status' => '1',
		))->row_array();

		if (!$target) {
			$this->_json(array('success' => false, 'message' => 'User not found or inactive'), 404);
		}

		if ((int)$target['user_id'] === (int)$this->current_user['user_id']) {
			$this->_json(array('success' => false, 'message' => 'Already logged in as this user'), 422);
		}

		if (!$this->_can_app_login($target)) {
			$this->_json(array('success' => false, 'message' => 'Target account cannot use the app'), 403);
		}

		$token = bin2hex(openssl_random_pseudo_bytes(32));
		$expires = date('Y-m-d H:i:s', strtotime('+12 hours'));

		// Replace only the target user's tokens — leave the admin session intact.
		$this->db->where('user_id', $user_id);
		$this->db->delete('pos_api_tokens');

		$this->db->insert('pos_api_tokens', array(
			'user_id' => $user_id,
			'token' => $token,
			'expires_at' => $expires,
		));

		$this->_json(array(
			'success' => true,
			'token' => $token,
			'expires_at' => $expires,
			'user' => $this->_user_payload($target),
			'message' => 'Login-as session created',
		));
	}

	/** Legacy login/forgot_pass — email reset link to SPA /reset-password */
	public function forgot_password()
	{
		$body = $this->_body();
		$email = isset($body['email']) ? trim($body['email']) : '';
		if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$this->_json(array('success' => false, 'message' => 'Valid email address is required'), 422);
		}

		$row = $this->db->get_where('users', array('email' => $email))->row_array();
		if (!$row) {
			$this->_json(array('success' => false, 'message' => 'Username or Email is Not Found!'), 404);
		}

		$user_id = (int)$row['user_id'];
		$token = (string)$row['password'];
		$reset_url = $this->_pos_app_reset_url($token, $user_id);

		$to = $row['email'];
		$subject = 'Password';
		$txt = 'Click on this link to reset your password. ' . $reset_url;
		$headers = "From: info@shahbazcollegeofpharmacy.edu.pk\r\n" .
			"CC: xeroraja@gmail.com";

		@mail($to, $subject, $txt, $headers);

		$this->_json(array(
			'success' => true,
			'message' => 'Reset password Link has been sent to your Registered Email Address',
		));
	}

	/** Validate reset link token (legacy: md5 password hash + user_id). */
	public function reset_password_check()
	{
		$token = trim((string)$this->input->get('token'));
		$user_id = (int)$this->input->get('user_id');
		if ($token === '' || $user_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Invalid reset link'), 400);
		}

		$user = $this->db->get_where('users', array('user_id' => $user_id))->row_array();
		if (!$user || (string)$user['password'] !== $token) {
			$this->_json(array('success' => false, 'message' => 'Invalid or expired reset link'), 404);
		}

		$this->_json(array(
			'success' => true,
			'user' => array(
				'user_id' => (int)$user['user_id'],
				'username' => $user['username'],
				'first_name' => isset($user['first_name']) ? $user['first_name'] : '',
				'last_name' => isset($user['last_name']) ? $user['last_name'] : '',
			),
		));
	}

	/** Set new password from email reset link. */
	public function reset_password()
	{
		$body = $this->_body();
		$token = isset($body['token']) ? trim((string)$body['token']) : '';
		$user_id = isset($body['user_id']) ? (int)$body['user_id'] : 0;
		$password = isset($body['password']) ? (string)$body['password'] : '';
		$confirm = isset($body['password_confirm']) ? (string)$body['password_confirm'] : '';

		if ($user_id <= 0 || $token === '') {
			$this->_json(array('success' => false, 'message' => 'Invalid reset link'), 400);
		}
		if ($password === '') {
			$this->_json(array('success' => false, 'message' => 'Password is required'), 422);
		}
		if ($password !== $confirm) {
			$this->_json(array('success' => false, 'message' => 'Your password and retype password didn\'t match!'), 422);
		}

		$user = $this->db->get_where('users', array('user_id' => $user_id))->row_array();
		if (!$user || (string)$user['password'] !== $token) {
			$this->_json(array('success' => false, 'message' => 'Invalid or expired reset link'), 404);
		}

		$this->db->where('user_id', $user_id);
		$this->db->update('users', array('password' => md5($password)));

		$this->_json(array(
			'success' => true,
			'message' => 'Your profile update successfully!',
		));
	}

	private function _pos_app_base_url()
	{
		$base = getenv('POS_APP_URL');
		if ($base) {
			return rtrim($base, '/');
		}
		return 'https://pos.shahbazcollegeofpharmacy.edu.pk';
	}

	private function _pos_app_reset_url($token, $user_id)
	{
		return $this->_pos_app_base_url() . '/reset-password?token=' . rawurlencode($token) . '&user_id=' . (int)$user_id;
	}

	public function me()
	{
		$this->_json(array(
			'success' => true,
			'user' => $this->_user_payload($this->current_user),
		));
	}

	/** Legacy Profile::index — current staff profile for Edit Profile screen */
	public function profile()
	{
		$user = $this->current_user;
		$designations = array();
		if (!empty($user['designation_id'])) {
			$ids = array();
			foreach (explode(',', (string) $user['designation_id']) as $id) {
				$id = (int) trim($id);
				if ($id > 0) {
					$ids[] = $id;
				}
			}
			if (count($ids)) {
				$rows = $this->db->where_in('designation_id', $ids)->get('designations')->result_array();
				foreach ($rows as $row) {
					$label = trim(
						(isset($row['designation_name']) ? $row['designation_name'] : '')
						. ' '
						. (isset($row['description']) ? $row['description'] : '')
					);
					if ($label !== '') {
						$designations[] = $label;
					}
				}
			}
		}

		$this->_json(array(
			'success' => true,
			'data' => array(
				'user_id' => (int) $user['user_id'],
				'first_name' => isset($user['first_name']) ? $user['first_name'] : '',
				'last_name' => isset($user['last_name']) ? $user['last_name'] : '',
				'email' => isset($user['email']) ? $user['email'] : '',
				'username' => isset($user['username']) ? $user['username'] : '',
				'role' => isset($user['role']) ? $user['role'] : '',
				'designations' => $designations,
				'image_url' => $this->_user_image_url($user),
			),
		));
	}

	/** Upload / replace signed-in user's profile photo (teacher_documents type Photo). */
	public function profile_photo_upload()
	{
		$user_id = (int) $this->current_user['user_id'];
		if (empty($_FILES['photo']['name']) || !is_uploaded_file($_FILES['photo']['tmp_name'])) {
			$this->_json(array('success' => false, 'message' => 'Photo file required'), 422);
		}

		$ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
		$allowed = array('gif', 'jpg', 'jpeg', 'png', 'webp');
		if ($ext !== '' && !in_array($ext, $allowed, true)) {
			$this->_json(array('success' => false, 'message' => 'Invalid image type'), 422);
		}
		if ($_FILES['photo']['size'] > 8 * 1024 * 1024) {
			$this->_json(array('success' => false, 'message' => 'File too large (max 8MB)'), 422);
		}

		if ($this->db->table_exists('teacher_documents')) {
			$this->db->where('teacher_id', $user_id);
			$this->db->where('type', 'Photo');
			$this->db->delete('teacher_documents');
		}

		$this->load->library('upload');
		$this->upload->initialize(array(
			'upload_path' => FCPATH . 'uploads/',
			'allowed_types' => implode('|', $allowed),
			'file_name' => uniqid('staff_photo_', true) . ($ext !== '' ? '.' . $ext : ''),
		));
		if (!$this->upload->do_upload('photo')) {
			$this->_json(array('success' => false, 'message' => 'Upload failed: ' . strip_tags($this->upload->display_errors('', ''))), 500);
		}
		$uploaded = $this->upload->data();
		$filename = isset($uploaded['file_name']) ? $uploaded['file_name'] : '';
		if ($filename === '') {
			$this->_json(array('success' => false, 'message' => 'Upload failed'), 500);
		}

		if ($this->db->table_exists('teacher_documents')) {
			$this->db->insert('teacher_documents', array(
				'teacher_id' => $user_id,
				'image' => $filename,
				'type' => 'Photo',
			));
		}

		$row = $this->db->get_where('users', array('user_id' => $user_id))->row_array();
		if ($row) {
			$this->current_user = $row;
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Profile photo updated',
			'image_url' => $this->_user_image_url($this->current_user),
			'user' => $this->_user_payload($this->current_user),
		));
	}

	/** Legacy Profile::update — first/last name + password (email/username locked) */
	public function update_profile()
	{
		$body = $this->_body();
		$first_name = isset($body['first_name']) ? trim((string) $body['first_name']) : '';
		$last_name = isset($body['last_name']) ? trim((string) $body['last_name']) : '';
		$password = isset($body['password']) ? (string) $body['password'] : '';
		$confirm = isset($body['password_confirm'])
			? (string) $body['password_confirm']
			: (isset($body['r-password']) ? (string) $body['r-password'] : '');

		if ($first_name === '' || $last_name === '') {
			$this->_json(array('success' => false, 'message' => 'First name and last name are required'), 422);
		}
		if ($password === '') {
			$this->_json(array('success' => false, 'message' => 'Password is required'), 422);
		}
		if ($password !== $confirm) {
			$this->_json(array(
				'success' => false,
				'message' => 'Your password and retype password didn\'t match!',
			), 422);
		}

		$user_id = (int) $this->current_user['user_id'];
		$this->db->where('user_id', $user_id)->update('users', array(
			'first_name' => $first_name,
			'last_name' => $last_name,
			'password' => md5($password),
		));

		$row = $this->db->get_where('users', array('user_id' => $user_id))->row_array();
		if ($row) {
			$this->current_user = $row;
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Your profile update successfully!',
			'user' => $this->_user_payload($this->current_user),
		));
	}

	/** Legacy top bar: designations, petty cash, quick-menu permissions */
	public function header_meta()
	{
		$this->_json(array(
			'success' => true,
			'data' => $this->_header_meta($this->current_user),
		));
	}

	/** Designation responsibilities + access rules for the signed-in user's designation */
	public function designation_detail($designation_id = 0)
	{
		$designation_id = (int) $designation_id;
		if ($designation_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Invalid designation'), 400);
		}

		$user_ids = $this->_user_designation_ids($this->current_user);
		if (!in_array($designation_id, $user_ids, true)) {
			$this->_json(array('success' => false, 'message' => 'Designation not assigned to this user'), 403);
		}

		$row = $this->db
			->select('designations.designation_id, designations.designation_name, designations.description, departments.department_name')
			->from('designations')
			->join('departments', 'departments.department_id = designations.department_id', 'inner')
			->where('designations.designation_id', $designation_id)
			->get()
			->row_array();
		if (!$row) {
			$this->_json(array('success' => false, 'message' => 'Designation not found'), 404);
		}

		$this->load->library('access_service');
		$loaded = $this->access_service->load_designation($designation_id);
		$access_sections = $this->access_service->summarize_granted_access(
			$loaded ? $loaded['values'] : array()
		);

		$this->_json(array(
			'success' => true,
			'data' => array(
				'designation_id' => $designation_id,
				'designation_name' => $row['designation_name'],
				'department_name' => $row['department_name'],
				'description' => isset($row['description']) ? $row['description'] : '',
				'access_sections' => $access_sections,
			),
		));
	}

	private function _user_designation_ids($user)
	{
		$ids = array();
		if (empty($user['designation_id'])) {
			return $ids;
		}
		foreach (explode(',', (string) $user['designation_id']) as $id) {
			$id = (int) trim($id);
			if ($id > 0) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private function _header_flag($is_admin, $access, $key)
	{
		return $is_admin || ($access && !empty($access[$key]));
	}

	private function _header_meta($user)
	{
		$is_admin = $this->_is_admin($user);
		$access = $this->_pos_access_row($user);
		$flag = function ($key) use ($is_admin, $access) {
			return $this->_header_flag($is_admin, $access, $key);
		};

		$designations = array();
		if (!empty($user['designation_id'])) {
			$ids = array();
			foreach (explode(',', (string)$user['designation_id']) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $ids[] = $id;
			}
			if ($ids) {
				$this->db->select('designation_id, designation_name, description');
				$this->db->from('designations');
				$this->db->where_in('designation_id', $ids);
				$designations = $this->db->get()->result_array();
			}
		}

		$petty_cash = null;
		$petty_rows = $this->db->get_where('petty_cash_college_wise', array(
			'assign_to' => $user['user_id'],
			'petty_status' => 1,
		))->result_array();
		if (count($petty_rows) > 0) {
			// Same active float the header links to — live balance must match
			// Accounts petty statement closing (not my_pettycash()'s first/any row).
			$petty_id = (int)$petty_rows[0]['id'];
			$petty_cash = array(
				'id' => $petty_id,
				'amount' => $this->_petty_live_balance($petty_id),
			);
		}

		$accounts = array(
			'account_details' => $flag('account_details'),
			'profit_distribution' => $flag('profit_distribution'),
			'chart_of_accounts' => $flag('chart_of_accounts'),
			'campus_petty_cash' => $flag('campus_petty_cash'),
			'advance_system' => $flag('advance_system'),
			'loan_approval_accounts' => $flag('loan_approval_accounts'),
			'dailyclosing' => $flag('dailyclosing'),
			'closing_reconcile' => $flag('closing_reconcile'),
			'bank_reconciliation' => $flag('bank_reconciliation'),
			'paypro_settlements' => $flag('bank_reconciliation'),
			'paypro_untagged' => $flag('bank_reconciliation'),
			'day_closing_report' => $flag('bank_reconciliation'),
		);
		$students = array(
			'student_add' => $flag('student_add'),
			'student_all' => $flag('student_all'),
		);
		$visitors = array(
			'visitor_add' => $flag('visitor_add'),
			'visitor_all' => $flag('visitor_all'),
		);

		return array(
			'designations' => $designations,
			'petty_cash' => $petty_cash,
			'show_accounts_menu' => $is_admin || in_array(true, $accounts, true),
			'accounts' => $accounts,
			'show_students_menu' => $is_admin || in_array(true, $students, true),
			'students' => $students,
			'show_expenses_menu' => $is_admin || ($access && (!empty($access['expense_sidebar']) || !empty($access['expense_verify_report']))),
			'expense_add' => $flag('expense_add'),
			'expense_all' => $flag('expense_all'),
			'expense_verify_report' => $flag('expense_verify_report'),
			'show_visitors_menu' => $is_admin || in_array(true, $visitors, true),
			'visitors' => $visitors,
			'legacy_root' => rtrim(base_url(), '/') . '/index.php',
		);
	}

	public function logout()
	{
		$token = $this->_token_from_request();
		if ($token) {
			$this->db->where('token', $token)->delete('pos_api_tokens');
		}
		$this->_json(array('success' => true));
	}

	public function my_permissions()
	{
		$this->_json(array('success' => true, 'data' => $this->_permissions()));
	}

	private function _pos_image_url($filename)
	{
		$filename = trim((string)$filename);
		if ($filename === '') return null;
		if (preg_match('#^https?://#i', $filename)) return $filename;
		return rtrim(base_url(), '/') . '/pos_images/' . str_replace('%2F', '/', rawurlencode($filename));
	}

	private function _decorate_images(&$rows)
	{
		foreach ($rows as &$row) {
			$row['image_url'] = $this->_pos_image_url(isset($row['image']) ? $row['image'] : '');
		}
	}

	/**
	 * Upload image for category / bundle (multipart field: image)
	 */
	public function upload_image()
	{
		$perms = $this->_permissions();
		if (empty($perms['can_manage_categories']) && empty($perms['can_manage_bundles'])) {
			$this->_json(array('success' => false, 'message' => 'Permission denied'), 403);
		}

		$filename = '';
		$this->load->library('s3_direct_storage');

		// Multipart file
		if (!empty($_FILES['image']['name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
			$ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
			$allowed = array('jpg', 'jpeg', 'png', 'gif', 'webp');
			if (!in_array($ext, $allowed)) {
				$this->_json(array('success' => false, 'message' => 'Only jpg, png, gif, webp allowed'), 422);
			}
			if ($_FILES['image']['size'] > 5 * 1024 * 1024) {
				$this->_json(array('success' => false, 'message' => 'Max 5MB image'), 422);
			}
			$filename = 'pos_' . date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
			$filename = $this->s3_direct_storage->put_uploaded_file('image', 'pos_images', $filename);
			if ($filename === false) {
				$this->_json(array('success' => false, 'message' => 'Upload failed'), 500);
			}
		} else {
			// Base64 fallback: { image_base64, filename }
			$body = $this->_body();
			$b64 = isset($body['image_base64']) ? $body['image_base64'] : '';
			if ($b64 === '') {
				$this->_json(array('success' => false, 'message' => 'No image uploaded'), 422);
			}
			if (preg_match('#^data:image/(\w+);base64,#', $b64, $m)) {
				$ext = strtolower($m[1]);
				if ($ext === 'jpeg') $ext = 'jpg';
				$b64 = substr($b64, strpos($b64, ',') + 1);
			} else {
				$ext = 'jpg';
			}
			$allowed = array('jpg', 'jpeg', 'png', 'gif', 'webp');
			if (!in_array($ext, $allowed)) {
				$this->_json(array('success' => false, 'message' => 'Invalid image type'), 422);
			}
			$bin = base64_decode($b64);
			if ($bin === false || strlen($bin) < 10) {
				$this->_json(array('success' => false, 'message' => 'Invalid image data'), 422);
			}
			if (strlen($bin) > 5 * 1024 * 1024) {
				$this->_json(array('success' => false, 'message' => 'Max 5MB image'), 422);
			}
			$filename = 'pos_' . date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
			$filename = $this->s3_direct_storage->put_contents($bin, 'pos_images', $filename, 'image/' . $ext);
			if ($filename === false) {
				$this->_json(array('success' => false, 'message' => 'Upload failed'), 500);
			}
		}

		$this->_json(array(
			'success' => true,
			'filename' => $filename,
			'image_url' => $this->_pos_image_url($filename),
		));
	}

	/* ---------- Catalog ---------- */

	public function categories()
	{
		$campus_id = (int)$this->input->get('campus_id');

		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$name = isset($body['name']) ? trim($body['name']) : '';
			$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
			if ($name === '') {
				$this->_json(array('success' => false, 'message' => 'Name required'), 422);
			}
			$this->_require_perm('can_manage_categories');
			$this->_require_campus_access($campus_id);
			$slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
			$this->db->insert('pos_categories', array(
				'campus_id' => $campus_id,
				'name' => $name,
				'slug' => $slug,
				'sort_order' => isset($body['sort_order']) ? (int)$body['sort_order'] : 0,
				'status' => 1,
				'image' => isset($body['image']) ? $body['image'] : null,
			));
			$this->_json(array('success' => true, 'category_id' => $this->db->insert_id()));
		}

		if ($campus_id > 0) {
			$this->_require_campus_access($campus_id);
		}

		$this->db->from('pos_categories');
		$this->db->where('status', 1);
		$this->db->group_start();
		$this->db->where('slug', 'all');
		if ($campus_id > 0) {
			$this->db->or_where('campus_id', $campus_id);
			$this->db->or_where('campus_id IS NULL', null, false);
		}
		$this->db->group_end();
		$this->db->order_by('sort_order', 'ASC');
		$this->db->order_by('category_id', 'ASC');
		$rows = $this->db->get()->result_array();
		$this->_decorate_images($rows);
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function update_category($category_id = 0)
	{
		$this->_require_perm('can_manage_categories');
		$body = $this->_body();
		$category_id = (int)$category_id;
		if (!$category_id) {
			$this->_json(array('success' => false, 'message' => 'Invalid id'), 422);
		}
		$cat = $this->db->get_where('pos_categories', array('category_id' => $category_id))->row_array();
		if ($cat && !empty($cat['campus_id'])) {
			$this->_require_campus_access($cat['campus_id']);
		}
		$data = array();
		if (isset($body['name'])) {
			$data['name'] = trim($body['name']);
			$data['slug'] = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $data['name']));
		}
		if (isset($body['campus_id'])) {
			$this->_require_campus_access((int)$body['campus_id']);
			$data['campus_id'] = (int)$body['campus_id'];
		}
		if (isset($body['sort_order'])) $data['sort_order'] = (int)$body['sort_order'];
		if (isset($body['status'])) $data['status'] = (int)$body['status'];
		if (isset($body['image'])) $data['image'] = $body['image'];
		if ($data) {
			$this->db->where('category_id', $category_id)->update('pos_categories', $data);
		}
		$this->_json(array('success' => true));
	}

	public function delete_category($category_id = 0)
	{
		$this->_require_perm('can_manage_categories');
		$category_id = (int)$category_id;
		$cat = $this->db->get_where('pos_categories', array('category_id' => $category_id))->row_array();
		if (!$cat) {
			$this->_json(array('success' => false, 'message' => 'Not found'), 404);
		}
		if ($cat['slug'] === 'all') {
			$this->_json(array('success' => false, 'message' => 'Cannot delete All'), 422);
		}
		if (!empty($cat['campus_id'])) {
			$this->_require_campus_access($cat['campus_id']);
		}
		$this->db->where('category_id', $category_id)->update('pos_categories', array('status' => 0));
		$this->_json(array('success' => true));
	}

	/**
	 * Direct items inside a category (not via bundle)
	 */
	public function category_items()
	{
		$category_id = (int)$this->input->get('category_id');
		$campus_id = (int)$this->input->get('campus_id');

		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$category_id = isset($body['category_id']) ? (int)$body['category_id'] : 0;
			$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
			$product_name_id = isset($body['product_name_id']) ? (int)$body['product_name_id'] : 0;
			$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : null;

			$this->_require_perm('can_manage_categories');
			if ($campus_id) {
				$this->_require_campus_access($campus_id);
			}

			if (!$category_id) {
				$this->_json(array('success' => false, 'message' => 'Category required'), 422);
			}

			if ($items) {
				$added = 0;
				foreach ($items as $item) {
					$pid = (int)$item['product_name_id'];
					if (!$pid) continue;
					$exists = $this->db->get_where('pos_category_items', array(
						'category_id' => $category_id,
						'product_name_id' => $pid,
					))->row_array();
					if ($exists) continue;
					$this->db->insert('pos_category_items', array(
						'category_id' => $category_id,
						'campus_id' => $campus_id ? $campus_id : null,
						'product_name_id' => $pid,
					));
					$added++;
				}
				$this->_json(array('success' => true, 'added' => $added));
			}

			if (!$product_name_id) {
				$this->_json(array('success' => false, 'message' => 'Product required'), 422);
			}
			$exists = $this->db->get_where('pos_category_items', array(
				'category_id' => $category_id,
				'product_name_id' => $product_name_id,
			))->row_array();
			if ($exists) {
				$this->_json(array('success' => true, 'category_item_id' => $exists['category_item_id'], 'message' => 'Already added'));
			}
			$this->db->insert('pos_category_items', array(
				'category_id' => $category_id,
				'campus_id' => $campus_id ? $campus_id : null,
				'product_name_id' => $product_name_id,
			));
			$this->_json(array('success' => true, 'category_item_id' => $this->db->insert_id()));
		}

		if (!$category_id) {
			$this->_json(array('success' => false, 'message' => 'category_id required'), 422);
		}

		$this->db->select('pos_category_items.*, product_names.product_name, MIN(products.sale_amount) as sale_amount, COUNT(products.product_id) as stock, MAX(NULLIF(products.product_image, "")) as product_image, MIN(products.campus_id) as stock_campus_id, MIN(products.room_id) as room_id, MIN(products.subroom_id) as subroom_id');
		$this->db->from('pos_category_items');
		$this->db->join('product_names', 'product_names.product_name_id = pos_category_items.product_name_id', 'inner');
		$this->db->join('products', 'products.product_name_id = pos_category_items.product_name_id AND products.saleable = 1 AND products.sold = 0 AND products.consume = 0 AND products.status = 1', 'left');
		if ($campus_id > 0) {
			$this->db->where('(products.campus_id = ' . (int)$campus_id . ' OR products.campus_id IS NULL)', null, false);
		}
		$this->db->where('pos_category_items.category_id', $category_id);
		$this->db->group_by('pos_category_items.category_item_id');
		$this->db->order_by('pos_category_items.sort_order', 'ASC');
		$rows = $this->db->get()->result_array();

		$base = rtrim(base_url(), '/');
		foreach ($rows as &$row) {
			$img = isset($row['product_image']) ? trim($row['product_image']) : '';
			$row['image_url'] = $img !== '' ? $base . '/inventory_images/' . str_replace('%2F', '/', rawurlencode($img)) : null;
			if ($campus_id > 0) {
				$row['campus_id'] = $campus_id;
			}
		}

		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function remove_category_item($category_item_id = 0)
	{
		$this->_require_perm('can_manage_categories');
		$category_item_id = (int)$category_item_id;
		$this->db->where('category_item_id', $category_item_id)->delete('pos_category_items');
		$this->_json(array('success' => true));
	}

	/**
	 * POS catalog: bundles + direct category items for a campus/category
	 */
	public function catalog()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$category_id = (int)$this->input->get('category_id');
		$q = trim((string)$this->input->get('q'));

		// Bundles
		$this->db->select('pos_bundles.*, pos_categories.name as category_name');
		$this->db->from('pos_bundles');
		$this->db->join('pos_categories', 'pos_categories.category_id = pos_bundles.category_id', 'left');
		$this->db->where('pos_bundles.status', 1);
		if ($campus_id > 0) {
			$this->db->group_start();
			$this->db->where('pos_bundles.campus_id', $campus_id);
			$this->db->or_where('pos_bundles.campus_id IS NULL', null, false);
			$this->db->group_end();
		}
		if ($category_id > 0) {
			$this->db->where('pos_bundles.category_id', $category_id);
		}
		if ($q !== '') {
			$this->db->like('pos_bundles.name', $q);
		}
		$this->db->order_by('pos_bundles.bundle_id', 'DESC');
		$bundles = $this->db->get()->result_array();
		foreach ($bundles as &$b) {
			$b['items'] = $this->_bundle_items($b['bundle_id']);
			$b['item_count'] = count($b['items']);
			$b['type'] = 'bundle';
			$b['image_url'] = $this->_pos_image_url(isset($b['image']) ? $b['image'] : '');
		}

		// Direct category items (only when a category selected, or all categories for campus)
		$items = array();
		if ($category_id > 0 || $campus_id > 0) {
			$this->db->select('pos_category_items.category_item_id, pos_category_items.category_id, pos_category_items.product_name_id, product_names.product_name, pos_categories.name as category_name, MIN(products.sale_amount) as sale_amount, COUNT(products.product_id) as stock, MAX(NULLIF(products.product_image, "")) as product_image, MIN(products.campus_id) as campus_id, MIN(products.room_id) as room_id, MIN(products.subroom_id) as subroom_id');
			$this->db->from('pos_category_items');
			$this->db->join('product_names', 'product_names.product_name_id = pos_category_items.product_name_id', 'inner');
			$this->db->join('pos_categories', 'pos_categories.category_id = pos_category_items.category_id', 'left');
			$this->db->join('products', 'products.product_name_id = pos_category_items.product_name_id AND products.saleable = 1 AND products.sold = 0 AND products.consume = 0 AND products.status = 1', 'left');
			if ($campus_id > 0) {
				$this->db->where('products.campus_id', $campus_id);
			}
			if ($category_id > 0) {
				$this->db->where('pos_category_items.category_id', $category_id);
			} elseif ($campus_id > 0) {
				$this->db->group_start();
				$this->db->where('pos_categories.campus_id', $campus_id);
				$this->db->or_where('pos_category_items.campus_id', $campus_id);
				$this->db->group_end();
			}
			if ($q !== '') {
				$this->db->like('product_names.product_name', $q);
			}
			$this->db->group_by('pos_category_items.category_item_id');
			$this->db->having('COUNT(products.product_id) >', 0);
			$items = $this->db->get()->result_array();
			$base = rtrim(base_url(), '/');
			foreach ($items as &$row) {
				$row['type'] = 'item';
				$img = isset($row['product_image']) ? trim($row['product_image']) : '';
				$row['image_url'] = $img !== '' ? $base . '/inventory_images/' . str_replace('%2F', '/', rawurlencode($img)) : null;
			}
		}

		$this->_json(array(
			'success' => true,
			'data' => array(
				'bundles' => $bundles,
				'items' => $items,
				'max_discount_percent' => $this->_max_discount_percent($campus_id),
			)
		));
	}

	/**
	 * Campus POS settings (max discount % for bundles + checkout lines).
	 * GET/POST campus_settings?campus_id=
	 */
	public function campus_settings()
	{
		$campus_id = (int)$this->input->get('campus_id');
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			if (isset($body['campus_id'])) {
				$campus_id = (int)$body['campus_id'];
			}
			if ($campus_id <= 0) {
				$this->_json(array('success' => false, 'message' => 'campus_id required'), 422);
			}
			$this->_require_campus_access($campus_id);
			$perms = $this->_permissions();
			if (empty($perms['can_manage_bundles']) && empty($perms['is_admin'])) {
				$this->_json(array('success' => false, 'message' => 'Bundle manage permission required'), 403);
			}
			if (!isset($body['max_discount_percent'])) {
				$this->_json(array('success' => false, 'message' => 'max_discount_percent required'), 422);
			}
			$max = $this->_save_max_discount_percent($campus_id, $body['max_discount_percent']);
			$this->_json(array(
				'success' => true,
				'campus_id' => $campus_id,
				'max_discount_percent' => $max,
			));
		}

		if ($campus_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'campus_id required'), 422);
		}
		$this->_require_campus_access($campus_id);
		$this->_json(array(
			'success' => true,
			'campus_id' => $campus_id,
			'max_discount_percent' => $this->_max_discount_percent($campus_id),
		));
	}

	/**
	 * Saleable item stock alerts for the selected POS campus.
	 * GET low_stock_alerts?campus_id=1
	 */
	public function low_stock_alerts()
	{
		$campus_id = (int)$this->input->get('campus_id');
		if ($campus_id < 1) {
			$this->_json(array('success' => false, 'message' => 'campus_id required'), 422);
		}
		$this->_require_campus_access($campus_id);
		$this->_ensure_low_stock_alert_column();

		$sql = "SELECT
				pn.product_name_id,
				pn.product_name,
				CAST(pn.low_stock_alert_qty AS UNSIGNED) AS alert_quantity,
				COUNT(p.product_id) AS stock,
				MAX(NULLIF(p.product_image, '')) AS product_image
			FROM product_names pn
			LEFT JOIN products p
				ON p.product_name_id = pn.product_name_id
				AND p.campus_id = ?
				AND p.saleable = 1
				AND p.sold = 0
				AND p.consume = 0
				AND p.status = 1
			WHERE pn.low_stock_alert_qty > 0
				AND COALESCE(pn.type, 0) = 0
				AND (
					EXISTS (
						SELECT 1 FROM pos_category_items pci
						LEFT JOIN pos_categories pc ON pc.category_id = pci.category_id
						WHERE pci.product_name_id = pn.product_name_id
							AND (
								pci.campus_id = ?
								OR pc.campus_id = ?
								OR pci.campus_id IS NULL
							)
					)
					OR EXISTS (
						SELECT 1 FROM products ph
						WHERE ph.product_name_id = pn.product_name_id
							AND ph.campus_id = ?
							AND ph.saleable = 1
					)
				)
			GROUP BY pn.product_name_id, pn.product_name, pn.low_stock_alert_qty
			HAVING COUNT(p.product_id) <= CAST(pn.low_stock_alert_qty AS UNSIGNED)
			ORDER BY COUNT(p.product_id) ASC, pn.product_name ASC";
		$rows = $this->db->query(
			$sql,
			array($campus_id, $campus_id, $campus_id, $campus_id)
		)->result_array();

		$out_of_stock = 0;
		foreach ($rows as &$row) {
			$row['product_name_id'] = (int)$row['product_name_id'];
			$row['stock'] = (int)$row['stock'];
			$row['alert_quantity'] = (int)$row['alert_quantity'];
			$row['shortage'] = max(0, $row['alert_quantity'] - $row['stock']);
			$row['severity'] = $row['stock'] <= 0 ? 'out' : 'low';
			if ($row['stock'] <= 0) $out_of_stock++;
			$img = isset($row['product_image']) ? trim((string)$row['product_image']) : '';
			$row['image_url'] = $img !== ''
				? rtrim(base_url(), '/') . '/inventory_images/' . str_replace('%2F', '/', rawurlencode($img))
				: null;
		}
		unset($row);

		$this->_json(array(
			'success' => true,
			'data' => $rows,
			'count' => count($rows),
			'out_of_stock_count' => $out_of_stock,
			'campus_id' => $campus_id,
		));
	}

	public function bundles()
	{
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$name = isset($body['name']) ? trim($body['name']) : '';
			$category_id = isset($body['category_id']) ? (int)$body['category_id'] : 0;
			$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
			$price = isset($body['price']) ? (float)$body['price'] : 0;
			$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : array();

			$this->_require_perm('can_manage_bundles');
			$this->_require_campus_access($campus_id);

			if ($name === '' || !$category_id) {
				$this->_json(array('success' => false, 'message' => 'Name and category required'), 422);
			}
			if (!count($items)) {
				$this->_json(array('success' => false, 'message' => 'Add at least one item'), 422);
			}

			$discount_check = $this->_validate_bundle_discount($items, $price, $campus_id);
			if (empty($discount_check['ok'])) {
				$this->_json(array('success' => false, 'message' => $discount_check['message']), 422);
			}

			$this->db->trans_start();
			$this->db->insert('pos_bundles', array(
				'category_id' => $category_id,
				'campus_id' => $campus_id,
				'name' => $name,
				'description' => isset($body['description']) ? $body['description'] : '',
				'price' => $price,
				'image' => isset($body['image']) ? $body['image'] : null,
				'status' => 1,
			));
			$bundle_id = $this->db->insert_id();
			foreach ($items as $item) {
				$this->db->insert('pos_bundle_items', array(
					'bundle_id' => $bundle_id,
					'product_name_id' => (int)$item['product_name_id'],
					'quantity' => isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1,
				));
			}
			$this->db->trans_complete();

			$this->_json(array('success' => true, 'bundle_id' => $bundle_id));
		}

		$category_id = (int)$this->input->get('category_id');
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->select('pos_bundles.*, pos_categories.name as category_name');
		$this->db->from('pos_bundles');
		$this->db->join('pos_categories', 'pos_categories.category_id = pos_bundles.category_id', 'left');
		$this->db->where('pos_bundles.status', 1);
		if ($category_id > 0) {
			$this->db->where('pos_bundles.category_id', $category_id);
		}
		if ($campus_id > 0) {
			$this->db->group_start();
			$this->db->where('pos_bundles.campus_id', $campus_id);
			$this->db->or_where('pos_bundles.campus_id IS NULL', null, false);
			$this->db->group_end();
		}
		$this->db->order_by('pos_bundles.bundle_id', 'DESC');
		$bundles = $this->db->get()->result_array();

		foreach ($bundles as &$b) {
			$b['items'] = $this->_bundle_items($b['bundle_id']);
			$b['item_count'] = count($b['items']);
			$b['image_url'] = $this->_pos_image_url(isset($b['image']) ? $b['image'] : '');
		}

		$this->_json(array('success' => true, 'data' => $bundles));
	}

	public function bundle($bundle_id = 0)
	{
		$bundle_id = (int)$bundle_id;
		$bundle = $this->db->get_where('pos_bundles', array('bundle_id' => $bundle_id))->row_array();
		if (!$bundle) {
			$this->_json(array('success' => false, 'message' => 'Not found'), 404);
		}

		if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'PUT') {
			$this->_require_perm('can_manage_bundles');
			if (!empty($bundle['campus_id'])) {
				$this->_require_campus_access($bundle['campus_id']);
			}
			$body = $this->_body();
			$data = array();
			if (isset($body['name'])) $data['name'] = trim($body['name']);
			if (isset($body['category_id'])) $data['category_id'] = (int)$body['category_id'];
			if (isset($body['campus_id'])) {
				$this->_require_campus_access((int)$body['campus_id']);
				$data['campus_id'] = (int)$body['campus_id'];
			}
			if (isset($body['price'])) $data['price'] = (float)$body['price'];
			if (isset($body['description'])) $data['description'] = $body['description'];
			if (isset($body['status'])) $data['status'] = (int)$body['status'];
			if (isset($body['image'])) $data['image'] = $body['image'];

			if (isset($body['items']) && is_array($body['items']) && isset($body['price'])) {
				$campus_for_check = isset($body['campus_id']) ? (int)$body['campus_id'] : (int)$bundle['campus_id'];
				$discount_check = $this->_validate_bundle_discount($body['items'], $body['price'], $campus_for_check);
				if (empty($discount_check['ok'])) {
					$this->_json(array('success' => false, 'message' => $discount_check['message']), 422);
				}
			} elseif (isset($body['price'])) {
				$current_items = $this->_bundle_items($bundle_id);
				$discount_check = $this->_validate_bundle_discount($current_items, $body['price'], (int)$bundle['campus_id']);
				if (empty($discount_check['ok'])) {
					$this->_json(array('success' => false, 'message' => $discount_check['message']), 422);
				}
			}

			$this->db->trans_start();
			if ($data) {
				$this->db->where('bundle_id', $bundle_id)->update('pos_bundles', $data);
			}
			if (isset($body['items']) && is_array($body['items'])) {
				$this->db->where('bundle_id', $bundle_id)->delete('pos_bundle_items');
				foreach ($body['items'] as $item) {
					$this->db->insert('pos_bundle_items', array(
						'bundle_id' => $bundle_id,
						'product_name_id' => (int)$item['product_name_id'],
						'quantity' => isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1,
					));
				}
			}
			$this->db->trans_complete();
			$this->_json(array('success' => true));
		}

		$bundle['items'] = $this->_bundle_items($bundle_id);
		$bundle['image_url'] = $this->_pos_image_url(isset($bundle['image']) ? $bundle['image'] : '');
		$this->_json(array('success' => true, 'data' => $bundle));
	}

	public function delete_bundle($bundle_id = 0)
	{
		$this->_require_perm('can_manage_bundles');
		$bundle_id = (int)$bundle_id;
		$bundle = $this->db->get_where('pos_bundles', array('bundle_id' => $bundle_id))->row_array();
		if (!$bundle) {
			$this->_json(array('success' => false, 'message' => 'Not found'), 404);
		}
		if (!empty($bundle['campus_id'])) {
			$this->_require_campus_access($bundle['campus_id']);
		}
		$this->db->where('bundle_id', $bundle_id)->update('pos_bundles', array('status' => 0));
		$this->_json(array('success' => true));
	}

	private function _bundle_items($bundle_id)
	{
		$this->db->select('pos_bundle_items.*, product_names.product_name');
		$this->db->from('pos_bundle_items');
		$this->db->join('product_names', 'product_names.product_name_id = pos_bundle_items.product_name_id', 'left');
		$this->db->where('pos_bundle_items.bundle_id', $bundle_id);
		return $this->db->get()->result_array();
	}

	public function products()
	{
		$q = trim((string)$this->input->get('q'));
		$campus_id = (int)$this->input->get('campus_id');

		// Full inventory catalog (optional campus filter). Images from products.product_image
		$this->db->select('product_names.product_name_id, product_names.product_name, MIN(products.sale_amount) as sale_amount, COUNT(products.product_id) as stock, MAX(NULLIF(products.product_image, "")) as product_image, MIN(products.campus_id) as campus_id, MIN(products.room_id) as room_id, MIN(products.subroom_id) as subroom_id');
		$this->db->from('product_names');
		$this->db->join('products', 'products.product_name_id = product_names.product_name_id', 'inner');
		$this->db->where(array(
			'products.saleable' => 1,
			'products.sold' => 0,
			'products.consume' => 0,
			'products.status' => 1,
		));
		if ($campus_id > 0) {
			$this->db->where('products.campus_id', $campus_id);
		}
		if ($q !== '') {
			$this->db->like('product_names.product_name', $q);
		}
		$this->db->group_by('product_names.product_name_id');
		$this->db->order_by('product_names.product_name', 'ASC');
		$this->db->limit(500);
		$rows = $this->db->get()->result_array();

		$base = rtrim(base_url(), '/');
		foreach ($rows as &$row) {
			$img = isset($row['product_image']) ? trim($row['product_image']) : '';
			$row['image_url'] = $img !== '' ? $base . '/inventory_images/' . str_replace('%2F', '/', rawurlencode($img)) : null;
		}

		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function product_stock()
	{
		$product_name_id = (int)$this->input->get('product_name_id');
		$campus_id = (int)$this->input->get('campus_id');

		$this->db->select('products.campus_id, products.room_id, products.subroom_id, campuses.campus_name, rooms.room_name, subrooms.subroom_name, products.sale_amount, COUNT(products.product_id) as quantity');
		$this->db->from('products');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where(array(
			'products.product_name_id' => $product_name_id,
			'products.saleable' => 1,
			'products.sold' => 0,
			'products.consume' => 0,
			'products.status' => 1,
		));
		if ($campus_id > 0) {
			$this->db->where('products.campus_id', $campus_id);
		}
		$this->db->group_by(array('products.campus_id', 'products.room_id', 'products.subroom_id'));
		$rows = $this->db->get()->result_array();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/**
	 * Global item location search for POS (campus / room / qty).
	 * Available units only; scoped to user's POS campuses (Admin = all).
	 */
	public function stock_search()
	{
		$q = trim((string)$this->input->get('q'));
		if (strlen($q) < 2) {
			$this->_json(array('success' => true, 'data' => array()));
		}

		$perms = $this->_permissions();
		$campus_id = (int)$this->input->get('campus_id');

		$this->db->select('product_names.product_name_id, product_names.product_name,
			COUNT(products.product_id) as stock,
			products.campus_id, products.room_id, products.subroom_id,
			MAX(campuses.campus_name) as campus_name,
			MAX(rooms.room_name) as room_name,
			MAX(subrooms.subroom_name) as subroom_name', false);
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'inner');
		$this->db->join('campuses', 'campuses.campus_id = products.campus_id', 'left');
		$this->db->join('rooms', 'rooms.room_id = products.room_id', 'left');
		$this->db->join('subrooms', 'subrooms.subroom_id = products.subroom_id', 'left');
		$this->db->where(array(
			'products.status' => 1,
			'products.sold' => 0,
			'products.consume' => 0,
		));
		$this->db->like('product_names.product_name', $q);
		if ($campus_id > 0) {
			if (!$perms['is_admin'] && !in_array($campus_id, $perms['campus_ids'], true)) {
				$this->_json(array('success' => false, 'message' => 'No access to this campus'), 403);
			}
			$this->db->where('products.campus_id', $campus_id);
		} elseif (!$perms['is_admin']) {
			if (!count($perms['campus_ids'])) {
				$this->_json(array('success' => true, 'data' => array()));
			}
			$this->db->where_in('products.campus_id', $perms['campus_ids']);
		}
		$this->db->group_by(array('products.product_name_id', 'products.campus_id', 'products.room_id', 'products.subroom_id'));
		$this->db->order_by('product_names.product_name', 'ASC');
		$this->db->limit(500);
		$rows = $this->db->get()->result_array();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function campuses()
	{
		$perms = $this->_permissions();
		$ids = array_values(array_unique(array_merge(
			$perms['campus_ids'],
			$perms['inventory_campus_ids']
		)));
		$this->db->from('campuses');
		$this->db->where('status', 1);
		if (!$perms['is_admin'] && count($ids)) {
			$this->db->where_in('campus_id', $ids);
		} elseif (!$perms['is_admin']) {
			$this->_json(array('success' => true, 'data' => array()));
		}
		$this->db->order_by('campus_name', 'ASC');
		$rows = $this->db->get()->result_array();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/** Campuses that appear on Daily Closing (active closing_persons) */
	public function closing_campuses()
	{
		$rows = $this->_closing_campus_rows();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	/** Persist selected campus for stock + sales (sale posts into that campus closing). */
	public function set_closing_campus()
	{
		$this->_ensure_pos_closing_campus_column();
		$body = $this->_body();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		if ($campus_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Campus required'), 422);
		}
		// Any accessible campus (POS / inventory) — not limited to closing_persons.
		$perms = $this->_permissions();
		$allowed = array_values(array_unique(array_merge(
			$perms['campus_ids'],
			$perms['inventory_campus_ids']
		)));
		if (!$perms['is_admin'] && !in_array($campus_id, $allowed, true)) {
			$this->_json(array('success' => false, 'message' => 'No access to this campus'), 403);
		}
		$exists = $this->db->get_where('campuses', array('campus_id' => $campus_id, 'status' => 1))->row_array();
		if (!$exists) {
			$this->_json(array('success' => false, 'message' => 'Campus not found'), 404);
		}

		$this->db->where('user_id', $this->current_user['user_id'])->update('users', array(
			'pos_closing_campus_id' => $campus_id,
		));
		$this->current_user['pos_closing_campus_id'] = $campus_id;

		$this->_json(array(
			'success' => true,
			'message' => 'Campus saved',
			'user' => $this->_user_payload($this->current_user),
		));
	}

	public function courses()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$this->db->like('campus_ids', (string)$campus_id);
		$rows = $this->db->get_where('courses', array('status' => 1))->result_array();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function classes()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$course_id = (int)$this->input->get('course_id');
		$rows = $this->db->get_where('classes', array(
			'campus_id' => $campus_id,
			'course_id' => $course_id,
			'status' => 1
		))->result_array();
		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function students()
	{
		$class_id = (int)$this->input->get('class_id');
		$q = trim((string)$this->input->get('q'));

		$this->db->select('students.student_id, students.first_name, students.last_name, students.roll_no, students.class_id, students.course_id, students.registration_date, students.status, students.mobile, sd.image as photo, sd.online_image');
		$this->db->from('students');
		$this->db->join(
			'(SELECT student_id, image, online_image FROM student_documents WHERE type = "Photo" GROUP BY student_id) sd',
			'sd.student_id = students.student_id',
			'left'
		);
		$this->db->where('students.status', 1);
		if ($class_id > 0) {
			$this->db->where('students.class_id', $class_id);
		}
		if ($q !== '') {
			$this->db->group_start();
			$this->db->like('students.first_name', $q);
			$this->db->or_like('students.last_name', $q);
			$this->db->or_like('students.roll_no', $q);
			$this->db->group_end();
		}
		$this->db->limit(100);
		$rows = $this->db->get()->result_array();

		$base = rtrim(base_url(), '/');
		foreach ($rows as &$row) {
			$online = isset($row['online_image']) ? trim($row['online_image']) : '';
			$photo = isset($row['photo']) ? trim($row['photo']) : '';
			if ($online !== '') {
				$row['image_url'] = $online;
			} elseif ($photo !== '') {
				$row['image_url'] = $base . '/uploads/' . str_replace('%2F', '/', rawurlencode($photo));
			} else {
				$row['image_url'] = null;
			}
		}

		$this->_json(array('success' => true, 'data' => $rows));
	}

	/**
	 * Legacy header "Any Query" — same match rules as /students/search (anyquery_student).
	 */
	public function any_query_search()
	{
		$q = trim((string)$this->input->get('q'));
		if ($q === '' || strlen($q) < 2) {
			$this->_json(array('success' => true, 'data' => array()));
		}

		$user = $this->current_user;
		$is_admin = $this->_is_admin($user);
		$access = $this->_pos_access_row($user);
		$class_ids = array();
		if (!$is_admin && $access && !empty($access['class_ids'])) {
			foreach (explode(',', (string)$access['class_ids']) as $id) {
				$id = (int)trim($id);
				if ($id > 0) $class_ids[] = $id;
			}
		}

		$rows = $this->_any_query_fetch_rows($q, $class_ids, $is_admin);
		$out = $this->_any_query_enrich_rows($rows);

		$this->_json(array('success' => true, 'data' => $out));
	}

	/** One SQL round-trip — no photo join (loaded in detail popup). */
	private function _any_query_fetch_rows($q, $class_ids, $is_admin)
	{
		$select = 'students.student_id, students.first_name, students.last_name, students.roll_no, students.cnic, students.mobile, students.status, students.contractor_id, students.reference_user_id, classes.name as class_name, classes.exam_no as student_exam, courses.course_name, machine_data.machine_id, reference_users.name as reference_name, reference_users.phone as reference_phone';

		$this->db->select($select, false);
		$this->db->from('students');
		$this->db->join('classes', 'classes.class_id = students.class_id', 'inner');
		$this->db->join('courses', 'classes.course_id = courses.course_id', 'inner');
		$this->db->join('machine_data', 'machine_data.teacher_student_id = students.student_id', 'inner');
		$this->db->join('reference_users', 'reference_users.reference_user_id = students.reference_user_id', 'left');
		$this->_any_query_apply_match($q);
		if (!$is_admin && $class_ids) {
			$this->db->where_in('classes.class_id', $class_ids);
		}
		$this->db->order_by('students.roll_no', 'ASC');
		$this->db->limit(25);
		return $this->db->get()->result_array();
	}

	private function _any_query_apply_match($q)
	{
		$compact = preg_replace('/[\s\-]/', '', $q);
		$is_numericish = $compact !== '' && preg_match('/^\d+$/', $compact);

		$this->db->group_start();
		if ($is_numericish && strlen($compact) >= 3) {
			// Fast prefix match on indexed-ish columns first (roll / phone / cnic).
			$this->db->like('students.roll_no', $q, 'after');
			$this->db->or_like('students.mobile', $compact, 'after');
			$this->db->or_like('students.cnic', $compact, 'after');
			$this->db->or_like('students.emergency_no', $compact, 'after');
		}
		$this->db->like('students.roll_no', $q);
		$this->db->or_like('students.cnic', $q);
		$this->db->or_like('students.mobile', $q);
		$this->db->or_like('students.emergency_no', $q);
		$this->db->or_like('students.first_name', $q);
		$this->db->or_like('students.last_name', $q);
		$this->db->or_like('students.father_name', $q);
		$this->db->or_like('reference_users.phone', $q);
		$this->db->or_like('reference_users.name', $q);
		$this->db->group_end();
	}

	/** Batch fee-plan + freeze lookups — avoids N+1 queries per row. */
	private function _any_query_enrich_rows($rows)
	{
		if (!$rows) {
			return array();
		}

		$ids = array();
		$inactive_ids = array();
		foreach ($rows as $row) {
			$sid = (int)$row['student_id'];
			if ($sid <= 0) continue;
			$ids[] = $sid;
			if ((int)$row['status'] === 0) {
				$inactive_ids[] = $sid;
			}
		}
		$ids = array_values(array_unique($ids));

		$payment_ids = array();
		if ($ids) {
			$this->db->select('DISTINCT student_id', false);
			$this->db->from('payments');
			$this->db->where('contract_id', 0);
			$this->db->where_in('student_id', $ids);
			foreach ($this->db->get()->result_array() as $p) {
				$payment_ids[(int)$p['student_id']] = true;
			}
		}

		$frozen_ids = array();
		if ($inactive_ids) {
			$this->db->select('student_id');
			$this->db->from('freeze_student');
			$this->db->where_in('student_id', $inactive_ids);
			foreach ($this->db->get()->result_array() as $f) {
				$frozen_ids[(int)$f['student_id']] = true;
			}
		}

		$out = array();
		foreach ($rows as $row) {
			$sid = (int)$row['student_id'];
			if ($sid <= 0) continue;

			$fee_alert = empty($payment_ids[$sid]) && (int)$row['contractor_id'] <= 0;

			$status_label = 'Active';
			if ((int)$row['status'] === 0) {
				$status_label = !empty($frozen_ids[$sid]) ? 'Freezed' : 'Deleted';
			}

			$reference = null;
			$ref_name = isset($row['reference_name']) ? trim($row['reference_name']) : '';
			$ref_phone = isset($row['reference_phone']) ? trim($row['reference_phone']) : '';
			if ($ref_name !== '' || $ref_phone !== '') {
				$reference = array('name' => $ref_name, 'phone' => $ref_phone);
			}

			$out[] = array(
				'student_id' => $sid,
				'roll_no' => isset($row['roll_no']) ? $row['roll_no'] : '',
				'first_name' => isset($row['first_name']) ? $row['first_name'] : '',
				'last_name' => isset($row['last_name']) ? $row['last_name'] : '',
				'cnic' => isset($row['cnic']) ? $row['cnic'] : '',
				'mobile' => isset($row['mobile']) ? $row['mobile'] : '',
				'class_name' => isset($row['class_name']) ? $row['class_name'] : '',
				'student_exam' => isset($row['student_exam']) ? $row['student_exam'] : '',
				'course_name' => isset($row['course_name']) ? $row['course_name'] : '',
				'machine_id' => isset($row['machine_id']) ? $row['machine_id'] : null,
				'status' => (int)$row['status'],
				'status_label' => $status_label,
				'fee_alert' => $fee_alert,
				'image_url' => null,
				'reference' => $reference,
			);
		}

		return $out;
	}

	/**
	 * Student detail popup — same core fields as CI /students/search (anyquery_student)
	 */
	public function student_detail($student_id = 0)
	{
		$student_id = (int)$student_id;
		if (!$student_id) {
			$this->_json(array('success' => false, 'message' => 'Invalid student'), 422);
		}

		$this->db->select('students.*, classes.name as class_name, classes.exam_no as student_exam, courses.course_name, courses.course_id');
		$this->db->from('students');
		$this->db->join('classes', 'classes.class_id = students.class_id', 'left');
		$this->db->join('courses', 'courses.course_id = classes.course_id', 'left');
		$this->db->where('students.student_id', $student_id);
		$student = $this->db->get()->row_array();
		if (!$student) {
			$this->_json(array('success' => false, 'message' => 'Student not found'), 404);
		}

		$base = rtrim(base_url(), '/');

		// Photo
		$photo_row = $this->db->get_where('student_documents', array(
			'student_id' => $student_id,
			'type' => 'Photo',
		))->row_array();
		$image_url = null;
		if ($photo_row) {
			if (!empty($photo_row['online_image'])) {
				$image_url = $photo_row['online_image'];
			} elseif (!empty($photo_row['image'])) {
				$image_url = $base . '/uploads/' . str_replace('%2F', '/', rawurlencode($photo_row['image']));
			}
		}

		// Machine ID
		$machine = $this->db->get_where('machine_data', array(
			'teacher_student_id' => $student_id,
		))->row_array();

		// Reference user
		$reference = null;
		if (!empty($student['reference_user_id'])) {
			$ref = $this->db->get_where('reference_users', array(
				'reference_user_id' => (int)$student['reference_user_id'],
			))->row_array();
			if ($ref) {
				$reference = array(
					'name' => isset($ref['name']) ? $ref['name'] : '',
					'phone' => isset($ref['phone']) ? $ref['phone'] : '',
				);
			}
		}

		// Contractor / contract
		$contractor = null;
		if (!empty($student['contract_id']) && (int)$student['contract_id'] > 0) {
			$contract = $this->db->get_where('contracts', array(
				'contract_id' => (int)$student['contract_id'],
			))->row_array();
			if ($contract) {
				$contractor = array(
					'contract_name' => isset($contract['contract_name']) ? $contract['contract_name'] : '',
					'contract_date' => isset($contract['contract_date']) ? $contract['contract_date'] : '',
				);
			}
		}

		// Shift
		$shift_name = null;
		if (isset($student['shift']) && $student['shift'] !== '' && $student['shift'] !== null) {
			$st_shift = $this->db->get_where('shifts', array('id' => $student['shift']))->row_array();
			$shift_name = $st_shift && isset($st_shift['name']) ? $st_shift['name'] : null;
		}

		// Study type
		$study_type_name = null;
		if (!empty($student['study_type'])) {
			$st_study = $this->db->get_where('study_type', array('name' => $student['study_type']))->row_array();
			$study_type_name = $st_study && isset($st_study['name']) ? $st_study['name'] : $student['study_type'];
		}

		// Documents checklist
		$docs = array(
			'id_card' => false,
			'photo' => false,
			'result_card' => false,
		);
		$doc_rows = $this->db->select('type')->from('student_documents')->where('student_id', $student_id)->get()->result_array();
		foreach ($doc_rows as $d) {
			$t = isset($d['type']) ? $d['type'] : '';
			if ($t === 'ID Card') $docs['id_card'] = true;
			if ($t === 'Photo') $docs['photo'] = true;
			if ($t === 'Result Card') $docs['result_card'] = true;
		}

		// Freeze / deleted status label
		$status_label = 'Active';
		if ((int)$student['status'] === 0) {
			$freeze = $this->db->get_where('freeze_student', array('student_id' => $student_id))->result_array();
			$status_label = count($freeze) > 0 ? 'Freezed' : 'Deleted';
		}

		$payment_plan = $this->db->get_where('payments', array(
			'student_id' => $student_id,
			'contract_id' => 0,
		))->num_rows();
		$fee_alert = ($payment_plan === 0 && (int)$student['contractor_id'] <= 0);

		$council_track = $this->_council_track_rows(
			$student_id,
			isset($student['cnic']) ? $student['cnic'] : '',
			isset($student['course_id']) ? (int)$student['course_id'] : 0
		);

		$this->_json(array(
			'success' => true,
			'permissions' => $this->_student_action_permissions(),
			'data' => array(
				'student_id' => (int)$student['student_id'],
				'roll_no' => $student['roll_no'],
				'first_name' => $student['first_name'],
				'last_name' => $student['last_name'],
				'father_name' => isset($student['father_name']) ? $student['father_name'] : '',
				'cnic' => isset($student['cnic']) ? $student['cnic'] : '',
				'mobile' => isset($student['mobile']) ? $student['mobile'] : '',
				'emergency_no' => isset($student['emergency_no']) ? $student['emergency_no'] : '',
				'class_name' => isset($student['class_name']) ? $student['class_name'] : '',
				'student_exam' => isset($student['student_exam']) ? $student['student_exam'] : '',
				'course_name' => isset($student['course_name']) ? $student['course_name'] : '',
				'course_id' => isset($student['course_id']) ? (int)$student['course_id'] : 0,
				'section' => isset($student['section']) ? $student['section'] : '',
				'shift' => $shift_name,
				'study_type' => $study_type_name,
				'student_card' => !empty($student['student_card']) ? 1 : 0,
				'contractor_id' => isset($student['contractor_id']) ? (int)$student['contractor_id'] : 0,
				'contract_id' => isset($student['contract_id']) ? (int)$student['contract_id'] : 0,
				'machine_id' => $machine && isset($machine['machine_id']) ? $machine['machine_id'] : null,
				'registration_date' => isset($student['registration_date']) ? $student['registration_date'] : '',
				'status' => (int)$student['status'],
				'status_label' => $status_label,
				'fee_alert' => $fee_alert,
				'image_url' => $image_url,
				'reference' => $reference,
				'contractor' => $contractor,
				'documents' => $docs,
				'council_track' => $council_track,
			),
		));
	}

	/** Council track rows — same data as getStudentResultRemarks() in custom_helper. */
	private function _council_track_rows($student_id, $cnic, $course_id = 0)
	{
		$student_id = (int)$student_id;
		$cnic = trim((string)$cnic);
		if ($student_id <= 0 && $cnic === '') {
			return array();
		}

		$base = rtrim(base_url(), '/');
		$bucket = 'https://shahbazcollege-legacy-uploads.s3.ap-south-1.amazonaws.com';
		$cloudfront = 'https://d10iw6eujrfvyr.cloudfront.net';

		if ($cnic !== '') {
			$this->db->select('*');
			$this->db->from('punjab_council_roll_number');
			$this->db->where('cnic', $cnic);
			$roll_results = $this->db->get()->result_array();
		} else {
			$roll_results = array();
		}

		$this->db->select('expenses.*, classes.name as class_name, classes.session, campuses.campus_name as campus_name');
		$this->db->from('expenses');
		$this->db->join('classes', 'classes.class_id = expenses.class_id', 'left');
		$this->db->join('campuses', 'campuses.campus_id = expenses.campus_id', 'left');
		$this->db->where('expenses.student_id', $student_id);
		$this->db->where('expenses.council_exam_no IS NOT NULL', null, false);
		$this->db->where('expenses.council_exam_no !=', '');
		$expense_results = $this->db->get()->result_array();

		$merged = array();
		foreach ($roll_results as $row) {
			$key = $row['class'] . '_' . $row['council_exam_no'];
			if (!isset($merged[$key])) {
				$merged[$key] = array(
					'class' => $row['class'],
					'council_exam_no' => $row['council_exam_no'],
					'roll_no' => '',
					'result_remarks' => '',
					'result_image' => '',
					'online_result_image' => '',
					'expense_date' => '',
					'expense_amount' => '',
					'expense_image' => '',
				);
			}
			$merged[$key]['roll_no'] = !empty($row['roll_no']) ? $row['roll_no'] : '';
			$merged[$key]['result_remarks'] = !empty($row['result_remarks']) ? $row['result_remarks'] : '';
			$merged[$key]['result_image'] = !empty($row['result_image']) ? $row['result_image'] : '';
			$merged[$key]['online_result_image'] = !empty($row['online_result_image']) ? $row['online_result_image'] : '';
		}

		foreach ($expense_results as $row) {
			$expense_class = !empty($row['class']) ? $row['class'] : '';
			$key = $expense_class . '_' . $row['council_exam_no'];
			if (!isset($merged[$key])) {
				$merged[$key] = array(
					'class' => $expense_class,
					'council_exam_no' => $row['council_exam_no'],
					'roll_no' => '',
					'result_remarks' => '',
					'result_image' => '',
					'online_result_image' => '',
					'expense_date' => '',
					'expense_amount' => '',
					'expense_image' => '',
				);
			}
			$merged[$key]['expense_date'] = !empty($row['date']) ? $row['date'] : '';
			$merged[$key]['expense_amount'] = !empty($row['amount']) ? $row['amount'] : '';
			$merged[$key]['expense_image'] = !empty($row['image']) ? $row['image'] : '';
		}

		uasort($merged, function ($a, $b) {
			if ($a['council_exam_no'] == $b['council_exam_no']) {
				if ($a['class'] == $b['class']) return 0;
				return ($a['class'] < $b['class']) ? -1 : 1;
			}
			return ($a['council_exam_no'] < $b['council_exam_no']) ? -1 : 1;
		});

		$out = array();
		foreach ($merged as $result) {
			$class_num = isset($result['class']) ? (int)$result['class'] : 0;
			if ($class_num === 1) {
				$class_label = '1st Year';
			} elseif ($class_num === 2) {
				$class_label = '2nd Year';
			} else {
				$class_label = '-';
			}

			$result_image_url = null;
			if (!empty($result['result_image'])) {
				if (empty($result['online_result_image'])) {
					$result_image_url = $base . '/' . ltrim($result['result_image'], '/');
				} else {
					$result_image_url = str_replace($bucket, $cloudfront, $result['online_result_image']);
				}
			}

			$expense_image_url = null;
			if (!empty($result['expense_image'])) {
				$expense_image_url = $base . '/' . ltrim($result['expense_image'], '/');
			}

			$out[] = array(
				'class_label' => $class_label,
				'council_exam_no' => isset($result['council_exam_no']) ? $result['council_exam_no'] : '',
				'expense_date' => !empty($result['expense_date']) ? $result['expense_date'] : '',
				'expense_amount' => !empty($result['expense_amount']) ? $result['expense_amount'] : '',
				'roll_no' => !empty($result['roll_no']) ? $result['roll_no'] : '',
				'result_remarks' => !empty($result['result_remarks']) ? $result['result_remarks'] : 'Pending',
				'result_image_url' => $result_image_url,
				'expense_image_url' => $expense_image_url,
			);
		}

		return $out;
	}

	/**
	 * Price for a single product for a student (applies free_item_rules)
	 */
	public function price()
	{
		$body = $this->_body();
		$product_name_id = (int)(isset($body['product_name_id']) ? $body['product_name_id'] : 0);
		$student_id = (int)(isset($body['student_id']) ? $body['student_id'] : 0);
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);

		$this->db->limit(1);
		$where = array(
			'product_name_id' => $product_name_id,
			'saleable' => 1,
			'sold' => 0,
			'consume' => 0,
			'status' => 1,
		);
		if ($campus_id > 0) {
			$where['campus_id'] = $campus_id;
		}
		$product = $this->db->get_where('products', $where)->row_array();
		if (!$product) {
			$this->_json(array('success' => false, 'message' => 'Out of stock'), 404);
		}

		$result = $this->_resolve_price($product_name_id, $product['sale_amount'], $student_id);
		$this->_json(array('success' => true, 'data' => $result));
	}

	private function _resolve_price($product_name_id, $sale_amount, $student_id)
	{
		$out = array(
			'product_name_id' => $product_name_id,
			'unit_price' => (float)$sale_amount,
			'is_free' => false,
			'reason' => null,
		);

		if (!$this->_can_claim_free($product_name_id, $student_id)) {
			if ($student_id) {
				$claim = $this->db->get_where('products', array(
					'student_id' => $student_id,
					'product_name_id' => $product_name_id,
					'sold_amount' => 0
				))->result_array();
				if (count($claim) > 0) {
					$out['reason'] = 'already_claimed';
				}
			}
			return $out;
		}

		$out['unit_price'] = 0;
		$out['is_free'] = true;
		$out['reason'] = 'free_rule';
		return $out;
	}

	/**
	 * Free rule = max 1 piece, one-time per student per product (not already sold free).
	 */
	private function _can_claim_free($product_name_id, $student_id)
	{
		$product_name_id = (int)$product_name_id;
		$student_id = (int)$student_id;
		if (!$product_name_id || !$student_id) {
			return false;
		}

		$claim = $this->db->get_where('products', array(
			'student_id' => $student_id,
			'product_name_id' => $product_name_id,
			'sold_amount' => 0
		))->result_array();
		if (count($claim) > 0) {
			return false;
		}

		$student = $this->db->get_where('students', array('student_id' => $student_id))->row_array();
		if (!$student || (int)$student['status'] !== 1) {
			return false;
		}

		$class_id = (int)$student['class_id'];
		$this->db->from('free_item_rules');
		$this->db->where("find_in_set($class_id, class_ids)");
		$this->db->where("find_in_set($product_name_id, product_name_ids)");
		$this->db->where('till_date >=', date('Y-m-d'));
		$free_check = $this->db->get()->result_array();

		if (count($free_check) > 0 && $student['registration_date'] >= $free_check[0]['student_admission_date']) {
			return true;
		}
		return false;
	}

	/**
	 * Consume at most 1 free unit for this product within the current cart quote.
	 */
	private function _take_free_unit($product_name_id, $student_id, &$claimed)
	{
		$product_name_id = (int)$product_name_id;
		if (!$product_name_id) return 0;
		if (!empty($claimed[$product_name_id])) return 0;
		if (!$this->_can_claim_free($product_name_id, $student_id)) return 0;
		$claimed[$product_name_id] = true;
		return 1;
	}

	/**
	 * Quote a cart (items + bundles) with free rules applied
	 */
	public function quote()
	{
		$body = $this->_body();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$quoted = $this->_quote_internal($body);
		if ($campus_id > 0) {
			$quoted = $this->_apply_line_discounts($quoted, isset($body['lines']) ? $body['lines'] : array(), $campus_id);
		} else {
			$quoted['discount'] = 0;
			$quoted['max_discount_percent'] = 0;
		}
		$this->_json(array(
			'success' => true,
			'data' => array(
				'lines' => $quoted['lines'],
				'subtotal' => $quoted['subtotal'],
				'discount' => isset($quoted['discount']) ? $quoted['discount'] : 0,
				'tax' => 0,
				'service' => 0,
				'total' => $quoted['total'],
				'max_discount_percent' => isset($quoted['max_discount_percent']) ? $quoted['max_discount_percent'] : 0,
			)
		));
	}

	/**
	 * Checkout: create order + mark inventory sold (same unit-row model as legacy POS)
	 */
	public function checkout()
	{
		$this->_require_perm('can_sell');
		$body = $this->_body();
		$student_id = (int)(isset($body['student_id']) ? $body['student_id'] : 0);
		$purchaser_type = isset($body['purchaser_type']) ? $body['purchaser_type'] : ($student_id ? 'student' : 'other');
		$purchaser_name = isset($body['purchaser_name']) ? $body['purchaser_name'] : '';
		$purchaser_phone = isset($body['purchaser_phone']) ? $body['purchaser_phone'] : '';
		$payment_method = isset($body['payment_method']) ? $body['payment_method'] : 'cash';
		$lines = isset($body['lines']) && is_array($body['lines']) ? $body['lines'] : array();

		if (!count($lines)) {
			$this->_json(array('success' => false, 'message' => 'Cart is empty'), 422);
		}

		// Selected campus required — sale posts into that campus's closing.
		$this->_ensure_pos_closing_campus_column();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		if ($campus_id <= 0) {
			$fresh = $this->db->select('pos_closing_campus_id')->get_where('users', array(
				'user_id' => $this->current_user['user_id'],
			))->row_array();
			$campus_id = $fresh ? (int)$fresh['pos_closing_campus_id'] : 0;
		}
		if ($campus_id <= 0) {
			$this->_json(array(
				'success' => false,
				'message' => 'Select a campus before creating an invoice',
			), 422);
		}
		$this->_require_campus_access($campus_id);

		// Force all lines onto the selected campus (stock + closing for that campus).
		foreach ($lines as &$line) {
			$line['campus_id'] = $campus_id;
		}
		unset($line);

		if ($student_id) {
			$student = $this->db->get_where('students', array('student_id' => $student_id))->row_array();
			if ($student) {
				$purchaser_name = trim($student['first_name'] . ' ' . $student['last_name']);
				$purchaser_phone = $student['mobile'];
			}
		}

		// Re-quote server-side
		$_POST = array(); // unused
		$quote_body = array('student_id' => $student_id, 'lines' => $lines, 'campus_id' => $campus_id);
		$quoted = $this->_quote_internal($quote_body);
		$quoted = $this->_apply_line_discounts($quoted, $lines, $campus_id);

		$campus = $this->db->get_where('campuses', array('campus_id' => $campus_id))->row_array();
		$code = $campus && !empty($campus['roll_no_code']) ? $campus['roll_no_code'] : 'POS';
		$invoice_no = $code . '-' . time();

		$this->db->trans_start();

		try {
			$this->db->insert('pos_orders', array(
				'invoice_no' => $invoice_no,
				'campus_id' => $campus_id,
				'student_id' => $student_id,
				'purchaser_type' => $purchaser_type,
				'purchaser_name' => $purchaser_name,
				'purchaser_phone' => $purchaser_phone,
				'subtotal' => $quoted['subtotal'],
				'discount' => isset($quoted['discount']) ? $quoted['discount'] : 0,
				'tax' => 0,
				'total' => $quoted['total'],
				'payment_method' => $payment_method,
				'payment_status' => 'paid',
				'sold_by' => $this->current_user['user_id'],
				'created_at' => $this->_local_now(),
			));
			$order_id = $this->db->insert_id();

			foreach ($quoted['lines'] as $line) {
				$this->db->insert('pos_order_items', array(
					'order_id' => $order_id,
					'item_type' => $line['type'],
					'ref_id' => $line['ref_id'],
					'name' => $line['name'],
					'quantity' => $line['quantity'],
					'unit_price' => $line['unit_price'],
					'line_total' => $line['line_total'],
					'is_free' => !empty($line['is_free']) ? 1 : 0,
					'campus_id' => $campus_id,
					'room_id' => $line['room_id'],
					'subroom_id' => $line['subroom_id'],
				));

				if ($line['type'] === 'bundle') {
					$parts = isset($line['parts']) ? $line['parts'] : $this->_expand_bundle_parts($line['ref_id'], $line['quantity'], $student_id);
					foreach ($parts as $part) {
						$base = isset($part['base_price']) ? (float)$part['base_price'] : (float)$part['unit_price'];
						$free_u = isset($part['free_units']) ? (int)$part['free_units'] : 0;
						$ok = $this->_mark_sold_units(
							$part['product_name_id'],
							$part['quantity'],
							$base,
							$invoice_no,
							$student_id,
							$purchaser_name,
							$purchaser_phone,
							$campus_id,
							isset($line['room_id']) ? $line['room_id'] : null,
							isset($line['subroom_id']) ? $line['subroom_id'] : null,
							$free_u
						);
						if (!$ok) {
							$this->db->trans_rollback();
							$this->_json(array('success' => false, 'message' => 'Insufficient stock for a bundle item'), 409);
						}
					}
				} else {
					$base = isset($line['base_price']) ? (float)$line['base_price'] : (float)$line['unit_price'];
					$free_u = isset($line['free_units']) ? (int)$line['free_units'] : (!empty($line['is_free']) ? (int)$line['quantity'] : 0);
					$ok = $this->_mark_sold_units(
						$line['ref_id'],
						$line['quantity'],
						$base,
						$invoice_no,
						$student_id,
						$purchaser_name,
						$purchaser_phone,
						$campus_id,
						$line['room_id'],
						$line['subroom_id'],
						$free_u
					);
					if (!$ok) {
						$this->db->trans_rollback();
						$this->_json(array('success' => false, 'message' => 'Insufficient stock'), 409);
					}
				}
			}

			$this->db->trans_complete();
		} catch (Exception $e) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Checkout failed'), 500);
		}

		if ($this->db->trans_status() === FALSE) {
			$this->_json(array('success' => false, 'message' => 'Checkout failed. Check stock.'), 500);
		}

		$this->_json(array(
			'success' => true,
			'data' => array(
				'order_id' => $order_id,
				'invoice_no' => $invoice_no,
				'total' => $quoted['total'],
				'campus_id' => $campus_id,
				'lines' => $quoted['lines'],
			)
		));
	}

	private function _quote_internal($body)
	{
		$student_id = (int)(isset($body['student_id']) ? $body['student_id'] : 0);
		$lines = isset($body['lines']) && is_array($body['lines']) ? $body['lines'] : array();
		$quoted = array();
		$subtotal = 0;
		$claimed = array(); // product_name_id => free already used in this cart

		foreach ($lines as $line) {
			$type = isset($line['type']) ? $line['type'] : 'item';
			$qty = isset($line['quantity']) ? max(1, (int)$line['quantity']) : 1;

			if ($type === 'bundle') {
				$bundle_id = (int)$line['ref_id'];
				$bundle = $this->db->get_where('pos_bundles', array('bundle_id' => $bundle_id, 'status' => 1))->row_array();
				if (!$bundle) continue;
				$items = $this->_bundle_items($bundle_id);
				$bundle_price = (float)$bundle['price'];
				$free_discount = 0;
				$part_details = array();

				foreach ($items as $bi) {
					$pid = (int)$bi['product_name_id'];
					$per = max(1, (int)$bi['quantity']);
					$total_units = $per * $qty;
					$this->db->limit(1);
					$p = $this->db->get_where('products', array(
						'product_name_id' => $pid,
						'saleable' => 1,
						'sold' => 0,
						'consume' => 0,
						'status' => 1,
					))->row_array();
					$base = $p ? (float)$p['sale_amount'] : 0;
					$free_units = $this->_take_free_unit($pid, $student_id, $claimed);
					$paid_units = max(0, $total_units - $free_units);
					$free_discount += $base * $free_units;

					$part_details[] = array(
						'product_name_id' => $pid,
						'product_name' => isset($bi['product_name']) ? $bi['product_name'] : '',
						'quantity' => $total_units,
						'free_units' => $free_units,
						'paid_units' => $paid_units,
						'base_price' => $base,
						'is_free' => ($free_units > 0 && $paid_units === 0),
						'unit_price' => $base,
					);
				}

				// Discount only 1 free piece value per eligible product — not × bundle qty
				$line_total = max(0, $bundle_price * $qty - $free_discount);
				$quoted[] = array(
					'type' => 'bundle',
					'ref_id' => $bundle_id,
					'name' => $bundle['name'],
					'quantity' => $qty,
					'unit_price' => $qty ? round($line_total / $qty, 2) : 0,
					'line_total' => round($line_total, 2),
					'is_free' => ($line_total <= 0),
					'free_units' => $free_discount > 0 ? 1 : 0,
					'parts' => $part_details,
					'campus_id' => isset($line['campus_id']) ? (int)$line['campus_id'] : null,
					'room_id' => isset($line['room_id']) ? (int)$line['room_id'] : null,
					'subroom_id' => isset($line['subroom_id']) ? (int)$line['subroom_id'] : null,
				);
				$subtotal += $line_total;
			} else {
				$product_name_id = (int)$line['ref_id'];
				$pn = $this->db->get_where('product_names', array('product_name_id' => $product_name_id))->row_array();
				$this->db->limit(1);
				$where = array(
					'product_name_id' => $product_name_id,
					'saleable' => 1,
					'sold' => 0,
					'consume' => 0,
					'status' => 1,
				);
				if (!empty($line['campus_id'])) $where['campus_id'] = (int)$line['campus_id'];
				$p = $this->db->get_where('products', $where)->row_array();
				$base = $p ? (float)$p['sale_amount'] : 0;
				$free_units = $this->_take_free_unit($product_name_id, $student_id, $claimed);
				$paid_units = max(0, $qty - $free_units);
				$line_total = $paid_units * $base;
				$unit = $qty > 0 ? round($line_total / $qty, 2) : $base;

				$quoted[] = array(
					'type' => 'item',
					'ref_id' => $product_name_id,
					'name' => $pn ? $pn['product_name'] : 'Item',
					'quantity' => $qty,
					'unit_price' => $unit,
					'base_price' => $base,
					'line_total' => round($line_total, 2),
					'is_free' => ($free_units > 0 && $paid_units === 0),
					'free_units' => $free_units,
					'paid_units' => $paid_units,
					'campus_id' => isset($line['campus_id']) ? (int)$line['campus_id'] : ($p ? (int)$p['campus_id'] : null),
					'room_id' => isset($line['room_id']) ? (int)$line['room_id'] : ($p ? (int)$p['room_id'] : null),
					'subroom_id' => isset($line['subroom_id']) ? (int)$line['subroom_id'] : ($p ? (int)$p['subroom_id'] : null),
				);
				$subtotal += $line_total;
			}
		}

		return array(
			'lines' => $quoted,
			'subtotal' => round($subtotal, 2),
			'total' => round($subtotal, 2),
		);
	}

	private function _expand_bundle_parts($bundle_id, $qty, $student_id)
	{
		$claimed = array();
		$items = $this->_bundle_items($bundle_id);
		$parts = array();
		foreach ($items as $bi) {
			$pid = (int)$bi['product_name_id'];
			$per = max(1, (int)$bi['quantity']);
			$total_units = $per * $qty;
			$this->db->limit(1);
			$p = $this->db->get_where('products', array(
				'product_name_id' => $pid,
				'saleable' => 1,
				'sold' => 0,
				'consume' => 0,
				'status' => 1,
			))->row_array();
			$base = $p ? (float)$p['sale_amount'] : 0;
			$free_units = $this->_take_free_unit($pid, $student_id, $claimed);
			$parts[] = array(
				'product_name_id' => $pid,
				'quantity' => $total_units,
				'free_units' => $free_units,
				'unit_price' => $base,
				'base_price' => $base,
			);
		}
		return $parts;
	}

	private function _mark_sold_units($product_name_id, $quantity, $unit_price, $invoice_no, $student_id, $purchaser_name, $purchaser_phone, $campus_id = null, $room_id = null, $subroom_id = null, $free_units = 0)
	{
		$free_units = max(0, (int)$free_units);
		for ($i = 0; $i < $quantity; $i++) {
			$this->db->limit(1);
			$where = array(
				'product_name_id' => $product_name_id,
				'sold' => 0,
				'saleable' => 1,
				'consume' => 0,
				'status' => 1,
			);
			if ($campus_id) $where['campus_id'] = $campus_id;
			if ($room_id) $where['room_id'] = $room_id;
			if ($subroom_id) $where['subroom_id'] = $subroom_id;

			$row = $this->db->get_where('products', $where)->row_array();
			if (!$row) {
				return false;
			}

			$sold_amount = ($i < $free_units) ? 0 : $unit_price;

			$this->db->where('product_id', $row['product_id'])->update('products', array(
				'sold' => 1,
				'sold_date' => date('Y-m-d'),
				'sold_amount' => $sold_amount,
				'invoice_no' => $invoice_no,
				'sold_by' => $this->current_user['user_id'],
				'student_id' => $student_id ? $student_id : 0,
				'purchaser_name' => $purchaser_name,
				'purchaser_phone' => $purchaser_phone,
			));
		}
		return true;
	}

	public function orders()
	{
		$this->_require_perm('can_view_history');
		$from = $this->input->get('from_date') ? $this->input->get('from_date') : date('Y-m-d', strtotime('-1 month'));
		$to = $this->input->get('to_date') ? $this->input->get('to_date') : date('Y-m-d');
		$perms = $this->_permissions();

		$this->db->select('pos_orders.*, users.first_name, users.last_name, students.roll_no AS student_roll', false);
		$this->db->from('pos_orders');
		$this->db->join('users', 'users.user_id = pos_orders.sold_by', 'left');
		$this->db->join('students', 'students.student_id = pos_orders.student_id', 'left');
		$this->db->where('DATE(pos_orders.created_at) >=', $from);
		$this->db->where('DATE(pos_orders.created_at) <=', $to);
		if (!$perms['is_admin']) {
			if (count($perms['campus_ids'])) {
				$this->db->where_in('pos_orders.campus_id', $perms['campus_ids']);
			} else {
				$this->db->where('pos_orders.sold_by', $this->current_user['user_id']);
			}
		}
		$this->db->order_by('pos_orders.order_id', 'DESC');
		$this->db->limit(100);
		$rows = $this->db->get()->result_array();

		// Attach sold products summary for list view
		if (count($rows) && $this->db->table_exists('pos_order_items')) {
			$ids = array();
			foreach ($rows as $r) {
				$ids[] = (int)$r['order_id'];
			}
			$ids = array_values(array_filter(array_unique($ids)));
			$items_by_order = array();
			if (count($ids)) {
				$this->db->select('order_id, item_type, ref_id, name, quantity, is_free', false);
				$this->db->from('pos_order_items');
				$this->db->where_in('order_id', $ids);
				$this->db->order_by('order_item_id', 'ASC');
				$items = $this->db->get()->result_array();
				foreach ($items as $it) {
					$oid = (int)$it['order_id'];
					if (!isset($items_by_order[$oid])) $items_by_order[$oid] = array();
					$qty = (int)$it['quantity'];
					$label = trim((string)$it['name']);
					if ($label === '') $label = 'Item';
					$item_type = isset($it['item_type']) ? trim((string)$it['item_type']) : 'item';
					$row = array(
						'item_type' => $item_type,
						'name' => $label,
						'quantity' => $qty,
						'is_free' => !empty($it['is_free']),
						'children' => array(),
					);
					if ($item_type === 'bundle') {
						$bundle_id = (int)$it['ref_id'];
						$bundleItems = $this->_bundle_items($bundle_id);
						foreach ($bundleItems as $bi) {
							$childQty = max(1, (int)$bi['quantity']) * max(1, $qty);
							$childName = trim((string)$bi['product_name']);
							if ($childName === '') $childName = 'Item';
							$row['children'][] = array(
								'name' => $childName,
								'quantity' => $childQty,
							);
						}
					}
					$items_by_order[$oid][] = $row;
				}
			}
			foreach ($rows as &$r) {
				$oid = (int)$r['order_id'];
				$line_items = isset($items_by_order[$oid]) ? $items_by_order[$oid] : array();
				$labels = array();
				foreach ($line_items as $li) {
					$lqty = (int)$li['quantity'];
					$lbl = $li['name'];
					if ($lqty > 1) $lbl .= ' ×' . $lqty;
					if (!empty($li['is_free'])) $lbl .= ' (free)';
					if ($li['item_type'] === 'bundle') $lbl = 'Bundle: ' . $lbl;
					$labels[] = $lbl;
					foreach ($li['children'] as $ch) {
						$cqty = (int)$ch['quantity'];
						$clbl = '↳ ' . $ch['name'];
						if ($cqty > 1) $clbl .= ' ×' . $cqty;
						$labels[] = $clbl;
					}
				}
				$r['student_roll'] = isset($r['student_roll']) && $r['student_roll'] !== null
					? (string)$r['student_roll']
					: '';
				$r['sold_by_name'] = trim(
					(isset($r['first_name']) ? $r['first_name'] : '') . ' ' .
					(isset($r['last_name']) ? $r['last_name'] : '')
				);
				$r['line_items'] = $line_items;
				$r['products'] = $labels;
				$r['products_summary'] = count($labels) ? implode(', ', $labels) : '';
				$r['item_count'] = count($line_items);
			}
			unset($r);
		} else {
			foreach ($rows as &$r) {
				$r['student_roll'] = isset($r['student_roll']) && $r['student_roll'] !== null
					? (string)$r['student_roll']
					: '';
				$r['sold_by_name'] = trim(
					(isset($r['first_name']) ? $r['first_name'] : '') . ' ' .
					(isset($r['last_name']) ? $r['last_name'] : '')
				);
				$r['line_items'] = array();
				$r['products'] = array();
				$r['products_summary'] = '';
				$r['item_count'] = 0;
			}
			unset($r);
		}

		if (count($rows)) {
			$invoice_nos = array();
			foreach ($rows as $r) {
				if (!empty($r['invoice_no'])) {
					$invoice_nos[] = (string)$r['invoice_no'];
				}
			}
			$return_by_invoice = $this->_orders_return_meta_batch($invoice_nos);
			foreach ($rows as &$r) {
				$inv = isset($r['invoice_no']) ? (string)$r['invoice_no'] : '';
				$meta = isset($return_by_invoice[$inv])
					? $return_by_invoice[$inv]
					: $this->_empty_order_return_meta();
				$r = array_merge($r, $meta);
			}
			unset($r);
		}

		$this->_json(array('success' => true, 'data' => $rows));
	}

	public function order($order_id = 0)
	{
		$order = $this->db->get_where('pos_orders', array('order_id' => (int)$order_id))->row_array();
		if (!$order) {
			$this->_json(array('success' => false, 'message' => 'Not found'), 404);
		}

		$perms = $this->_permissions();
		$is_seller = !empty($order['sold_by']) && (int)$order['sold_by'] === (int)$this->current_user['user_id'];
		if (!$perms['is_admin'] && empty($perms['can_view_history']) && !$is_seller) {
			$this->_json(array('success' => false, 'message' => 'Permission denied'), 403);
		}
		if (!empty($order['campus_id']) && !$is_seller) {
			$this->_require_campus_access($order['campus_id']);
		}

		$campus = null;
		if (!empty($order['campus_id'])) {
			$campus = $this->db->get_where('campuses', array('campus_id' => (int)$order['campus_id']))->row_array();
		}
		$seller = null;
		if (!empty($order['sold_by'])) {
			$seller = $this->db->get_where('users', array('user_id' => (int)$order['sold_by']))->row_array();
		}
		$student = null;
		if (!empty($order['student_id'])) {
			$student = $this->db->select('student_id, first_name, last_name, roll_no, mobile')
				->from('students')
				->where('student_id', (int)$order['student_id'])
				->get()
				->row_array();
		}

		$items = $this->db->get_where('pos_order_items', array('order_id' => (int)$order_id))->result_array();

		$order['campus_name'] = $campus && isset($campus['campus_name']) ? $campus['campus_name'] : '';
		$order['sold_by_name'] = $seller
			? trim((isset($seller['first_name']) ? $seller['first_name'] : '') . ' ' . (isset($seller['last_name']) ? $seller['last_name'] : ''))
			: '';
		$order['student_roll'] = $student && isset($student['roll_no']) ? $student['roll_no'] : '';
		$order = array_merge($order, $this->_order_return_meta(isset($order['invoice_no']) ? $order['invoice_no'] : ''));

		$this->_json(array(
			'success' => true,
			'data' => array(
				'order' => $order,
				'items' => $items,
			),
		));
	}

	private function _require_return_perm()
	{
		$perms = $this->_permissions();
		if (!$perms['is_admin'] && empty($perms['can_view_history']) && empty($perms['can_sell'])) {
			$this->_json(array('success' => false, 'message' => 'Permission denied'), 403);
		}
		return $perms;
	}

	private function _product_closing_tagged($closing_id)
	{
		return !($closing_id === null || $closing_id === '' || $closing_id === '0' || (int)$closing_id === 0);
	}

	/**
	 * Live petty balance for a float — same formula as Accountsapi::_petty_live_balance
	 * / statement closing as of end of today (not DB remaining_amount).
	 */
	private function _petty_live_balance($pettyId)
	{
		$pettyId = (int)$pettyId;
		if ($pettyId <= 0 || !$this->db->table_exists('petty_cash_college_wise')) {
			return 0.0;
		}
		$petty = $this->db->query(
			'SELECT * FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array($pettyId)
		)->row_array();
		if (!$petty) {
			return 0.0;
		}

		$asOf = date('Y-m-d') . ' 23:59:59';
		$open = (float)$petty['opening_balance'];
		$assignTo = (int)$petty['assign_to'];
		$givenDate = !empty($petty['given_date']) ? $petty['given_date'] : '1970-01-01';

		$expenseAmt = 0.0;
		if ($this->db->table_exists('expenses')) {
			$expenseRow = $this->db->query(
				"SELECT SUM(amount) as amount FROM expenses
				 WHERE add_by_id = ?
				   AND actual_date >= ?
				   AND actual_date <= ?
				   AND paid_type = 'cash'
				   AND expense_id NOT IN (SELECT expense_id FROM bank_reconciliation_statement WHERE expense_id IS NOT NULL)",
				array($assignTo, $givenDate, $asOf)
			)->row_array();
			$expenseAmt = (float)(isset($expenseRow['amount']) ? $expenseRow['amount'] : 0);
		}

		$revAmt = 0.0;
		if ($this->db->table_exists('cash_reversal')) {
			$revRow = $this->db->query(
				"SELECT SUM(cash_reversal.amount) as amount
				 FROM cash_reversal
				 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
				 WHERE expenses.add_by_id = ?
				   AND cash_reversal.created_at >= ?
				   AND cash_reversal.created_at <= ?",
				array($assignTo, $givenDate . ' 00:00:00', $asOf)
			)->row_array();
			$revAmt = (float)(isset($revRow['amount']) ? $revRow['amount'] : 0);
		}

		$debit = 0.0;
		$credit = 0.0;
		if ($this->db->table_exists('petty_cash_history')) {
			$hist = $this->db->query(
				"SELECT
					SUM(CASE WHEN debit_credit = 'D' THEN amount_given ELSE 0 END) as debit_amount,
					SUM(CASE WHEN debit_credit = 'C' THEN amount_given ELSE 0 END) as credit_amount
				 FROM petty_cash_history
				 WHERE transaction_pettycash_account = ?
				   AND created_at <= ?",
				array($pettyId, $asOf)
			)->row_array();
			$debit = (float)(isset($hist['debit_amount']) ? $hist['debit_amount'] : 0);
			$credit = (float)(isset($hist['credit_amount']) ? $hist['credit_amount'] : 0);
		}

		return round(($open + $debit + $revAmt) - $credit - $expenseAmt, 2);
	}

	private function _my_pettycash_balance()
	{
		$user_id = (int)$this->current_user['user_id'];
		if ($user_id <= 0 || !$this->db->table_exists('petty_cash_college_wise')) {
			return 0.0;
		}
		// Prefer active float (matches top-bar / statement link).
		$cash = $this->db->get_where('petty_cash_college_wise', array(
			'assign_to' => $user_id,
			'petty_status' => 1,
		))->row_array();
		if (!$cash || empty($cash['id'])) {
			$cash = $this->db->get_where('petty_cash_college_wise', array('assign_to' => $user_id))->row_array();
		}
		if (!$cash || empty($cash['id'])) {
			return 0.0;
		}
		return $this->_petty_live_balance((int)$cash['id']);
	}

	private function _return_expense_category_id()
	{
		if (!$this->db->table_exists('default_return_category_inventory')) {
			return 0;
		}
		$row = $this->db->get_where('default_return_category_inventory', array('id' => 1))->row_array();
		return $row && !empty($row['expense_category_id']) ? (int)$row['expense_category_id'] : 0;
	}

	private function _order_by_invoice($invoice_no)
	{
		$invoice_no = trim((string)$invoice_no);
		if ($invoice_no === '' || !$this->db->table_exists('pos_orders')) {
			return null;
		}
		return $this->db->get_where('pos_orders', array('invoice_no' => $invoice_no))->row_array();
	}

	private function _empty_order_return_meta()
	{
		return array(
			'return_status' => 'none',
			'returned_units' => 0,
			'returnable_units' => 0,
			'total_sold_units' => 0,
			'can_return' => false,
		);
	}

	private function _order_return_meta_from_counts($returned, $returnable, $total)
	{
		$returned = (int)$returned;
		$returnable = (int)$returnable;
		$total = (int)$total;
		$status = 'none';
		if ($returned > 0 && $returnable <= 0) {
			$status = 'full';
		} elseif ($returned > 0 && $returnable > 0) {
			$status = 'partial';
		}
		return array(
			'return_status' => $status,
			'returned_units' => $returned,
			'returnable_units' => $returnable,
			'total_sold_units' => $total,
			'can_return' => $returnable > 0,
		);
	}

	private function _order_return_meta($invoice_no)
	{
		$invoice_no = trim((string)$invoice_no);
		if ($invoice_no === '' || !$this->db->table_exists('products')) {
			return $this->_empty_order_return_meta();
		}
		$row = $this->db->query(
			"SELECT COUNT(*) AS total_sold_units,
				SUM(CASE WHEN return_status = 1 THEN 1 ELSE 0 END) AS returned_units,
				SUM(CASE WHEN return_status = 0 AND sold = 1 THEN 1 ELSE 0 END) AS returnable_units
			 FROM products WHERE invoice_no = ? AND sold = 1",
			array($invoice_no)
		)->row_array();
		if (!$row) {
			return $this->_empty_order_return_meta();
		}
		return $this->_order_return_meta_from_counts(
			isset($row['returned_units']) ? $row['returned_units'] : 0,
			isset($row['returnable_units']) ? $row['returnable_units'] : 0,
			isset($row['total_sold_units']) ? $row['total_sold_units'] : 0
		);
	}

	private function _orders_return_meta_batch($invoice_nos)
	{
		$out = array();
		$invoice_nos = array_values(array_filter(array_unique(array_map('strval', $invoice_nos))));
		if (!count($invoice_nos)) {
			return $out;
		}
		foreach ($invoice_nos as $inv) {
			$out[$inv] = $this->_empty_order_return_meta();
		}
		if (!$this->db->table_exists('products')) {
			return $out;
		}
		$this->db->select(
			'products.invoice_no,
			 COUNT(*) AS total_sold_units,
			 SUM(CASE WHEN return_status = 1 THEN 1 ELSE 0 END) AS returned_units,
			 SUM(CASE WHEN return_status = 0 AND sold = 1 THEN 1 ELSE 0 END) AS returnable_units',
			false
		);
		$this->db->from('products');
		$this->db->where('sold', 1);
		$this->db->where_in('invoice_no', $invoice_nos);
		$this->db->group_by('products.invoice_no');
		$rows = $this->db->get()->result_array();
		foreach ($rows as $row) {
			$inv = (string)$row['invoice_no'];
			$out[$inv] = $this->_order_return_meta_from_counts(
				isset($row['returned_units']) ? $row['returned_units'] : 0,
				isset($row['returnable_units']) ? $row['returnable_units'] : 0,
				isset($row['total_sold_units']) ? $row['total_sold_units'] : 0
			);
		}
		return $out;
	}

	private function _assert_return_invoice_access($invoice_no)
	{
		$order = $this->_order_by_invoice($invoice_no);
		if (!$order) {
			$this->_json(array('success' => false, 'message' => 'Invoice not found'), 404);
		}
		$perms = $this->_require_return_perm();
		$is_seller = !empty($order['sold_by']) && (int)$order['sold_by'] === (int)$this->current_user['user_id'];
		if (!$perms['is_admin'] && empty($perms['can_view_history']) && !$is_seller && empty($perms['can_sell'])) {
			$this->_json(array('success' => false, 'message' => 'Permission denied'), 403);
		}
		if (!empty($order['campus_id']) && !$is_seller) {
			$this->_require_campus_access($order['campus_id']);
		}
		return array($order, $perms);
	}

	private function _returnable_units($invoice_no, $product_name_id = null)
	{
		$this->db->select('products.*, product_names.product_name', false);
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'inner');
		$this->db->where(array(
			'products.invoice_no' => $invoice_no,
			'products.return_status' => 0,
			'products.sold' => 1,
		));
		if ($product_name_id !== null) {
			$this->db->where('products.product_name_id', (int)$product_name_id);
		}
		$this->db->order_by('products.product_id', 'ASC');
		$rows = $this->db->get()->result_array();
		usort($rows, function ($a, $b) {
			$aOpen = $this->_product_closing_tagged(isset($a['closing_id']) ? $a['closing_id'] : null) ? 1 : 0;
			$bOpen = $this->_product_closing_tagged(isset($b['closing_id']) ? $b['closing_id'] : null) ? 1 : 0;
			if ($aOpen !== $bOpen) return $aOpen - $bOpen;
			return (int)$a['product_id'] - (int)$b['product_id'];
		});
		return $rows;
	}

	private function _return_preview_lines($invoice_no)
	{
		$this->db->select(
			'products.product_name_id, product_names.product_name,
			 COUNT(*) AS returnable_qty,
			 SUM(CASE WHEN products.closing_id IS NOT NULL AND products.closing_id != "" AND products.closing_id != "0" THEN 1 ELSE 0 END) AS closed_qty,
			 SUM(products.sold_amount) AS total_sold_price',
			false
		);
		$this->db->from('products');
		$this->db->join('product_names', 'product_names.product_name_id = products.product_name_id', 'inner');
		$this->db->where(array(
			'products.invoice_no' => $invoice_no,
			'products.return_status' => 0,
			'products.sold' => 1,
		));
		$this->db->group_by('products.product_name_id');
		$this->db->order_by('product_names.product_name', 'ASC');
		$rows = $this->db->get()->result_array();
		$lines = array();
		$total_units = 0;
		$closed_units = 0;
		foreach ($rows as $row) {
			$qty = (int)$row['returnable_qty'];
			$closed = (int)$row['closed_qty'];
			$open = max(0, $qty - $closed);
			$total_units += $qty;
			$closed_units += $closed;
			$lines[] = array(
				'product_name_id' => (int)$row['product_name_id'],
				'product_name' => $row['product_name'],
				'returnable_qty' => $qty,
				'closed_qty' => $closed,
				'open_qty' => $open,
				'total_sold_price' => (float)$row['total_sold_price'],
			);
		}
		$closing_status = 'none';
		if ($total_units > 0) {
			if ($closed_units <= 0) $closing_status = 'open';
			elseif ($closed_units >= $total_units) $closing_status = 'closed';
			else $closing_status = 'mixed';
		}
		return array($lines, $closing_status, $total_units, $closed_units);
	}

	private function _restock_from_sold_row($product)
	{
		$copy = array(
			'campus_id' => $product['campus_id'],
			'room_id' => $product['room_id'],
			'subroom_id' => $product['subroom_id'],
			'product_name_id' => $product['product_name_id'],
			'product_image' => $product['product_image'],
			'online_product_image' => isset($product['online_product_image']) ? $product['online_product_image'] : '',
			'purchase_slip' => $product['purchase_slip'],
			'online_purchase_slip' => isset($product['online_purchase_slip']) ? $product['online_purchase_slip'] : '',
			'product_quantity' => $product['product_quantity'],
			'remaining_quantity' => $product['remaining_quantity'],
			'qr_code' => $product['qr_code'],
			'estimated_price' => $product['estimated_price'],
			'product_guarantee' => $product['product_guarantee'],
			'product_guarantee_start_date' => $product['product_guarantee_start_date'],
			'product_guarantee_end_date' => $product['product_guarantee_end_date'],
			'remarks' => $product['remarks'],
			'date' => $product['date'],
			'add_by' => $product['add_by'],
			'last_edit' => $product['last_edit'],
			'clear_by' => $product['clear_by'],
			'status' => $product['status'],
			'consumeable' => $product['consumeable'],
			'consume' => $product['consume'],
			'consume_reason' => $product['consume_reason'],
			'consume_date' => $product['consume_date'],
			'sale_quantity' => $product['sale_quantity'],
			'move_quantity' => $product['move_quantity'],
			'upload_image' => $product['upload_image'],
			'delete_image' => $product['delete_image'],
			'po_no' => $product['po_no'],
			'grn_no' => $product['grn_no'],
			'sale_id' => $product['sale_id'],
			'user_id' => $product['user_id'],
			'reponsilble_user_id' => $product['reponsilble_user_id'],
			'saleable' => $product['saleable'],
			'sale_amount' => $product['sale_amount'],
			'expire' => $product['expire'],
			'expire_date' => $product['expire_date'],
			'returnable' => $product['returnable'],
			'sold_amount' => '',
			'sold' => 0,
			'invoice_no' => '',
			'sold_date' => '',
			'sold_by' => 0,
			'student_id' => 0,
			'purchaser_name' => '',
			'purchaser_phone' => '',
			'purchase_no' => isset($product['purchase_no']) ? $product['purchase_no'] : '',
			'return_status' => 0,
			'return_by' => 0,
		);
		$this->db->insert('products', $copy);
	}

	private function _return_one_unit($product, $needs_petty_expense)
	{
		$sold_amount = (float)$product['sold_amount'];
		if ($needs_petty_expense && $sold_amount > 0) {
			$balance = $this->_my_pettycash_balance();
			if ($balance < $sold_amount) {
				return array(false, 'Not enough petty cash balance for refund (need ' . number_format($sold_amount, 2) . ')');
			}
			$expense_category_id = $this->_return_expense_category_id();
			if ($expense_category_id <= 0 || !$this->db->table_exists('expenses')) {
				return array(false, 'Return expense category is not configured');
			}
			$purpose = 'Product (' . $product['product_name'] . ') Return To '
				. $product['purchaser_name'] . ' ' . $product['purchaser_phone']
				. ' Purchased on ' . $product['sold_date'];
			$this->db->insert('expenses', array(
				'date' => date('Y-m-d'),
				'actual_date' => date('Y-m-d H:i:s'),
				'purpose' => $purpose,
				'title' => 'Product Return',
				'amount' => $sold_amount,
				'add_by' => trim(
					(isset($this->current_user['first_name']) ? $this->current_user['first_name'] : '') . ' '
					. (isset($this->current_user['last_name']) ? $this->current_user['last_name'] : '')
				),
				'add_by_id' => (int)$this->current_user['user_id'],
				'last_edit' => trim(
					(isset($this->current_user['first_name']) ? $this->current_user['first_name'] : '') . ' '
					. (isset($this->current_user['last_name']) ? $this->current_user['last_name'] : '')
				),
				'expense_category_id' => $expense_category_id,
				'campus_id' => $product['campus_id'],
				'payment_type' => 'cash',
				'paid_type' => 'cash',
				'approved_status' => 1,
			));
		}

		$this->db->where('product_id', (int)$product['product_id'])->update('products', array(
			'return_status' => 1,
			'return_by' => (int)$this->current_user['user_id'],
		));
		$this->_restock_from_sold_row($product);
		return array(true, null);
	}

	/**
	 * GET return_preview?invoice_no=
	 * Returnable lines + whether closing already tagged (petty cash refund needed).
	 */
	public function return_preview()
	{
		$invoice_no = trim((string)$this->input->get('invoice_no'));
		if ($invoice_no === '') {
			$this->_json(array('success' => false, 'message' => 'invoice_no required'), 400);
		}
		list($order,) = $this->_assert_return_invoice_access($invoice_no);
		list($lines, $closing_status, $total_units, $closed_units) = $this->_return_preview_lines($invoice_no);
		$return_meta = $this->_order_return_meta($invoice_no);
		$this->_json(array(
			'success' => true,
			'data' => array_merge(array(
				'invoice_no' => $invoice_no,
				'order_id' => (int)$order['order_id'],
				'purchaser_name' => isset($order['purchaser_name']) ? $order['purchaser_name'] : '',
				'created_at' => isset($order['created_at']) ? $order['created_at'] : '',
				'lines' => $lines,
				'closing_status' => $closing_status,
				'requires_petty_cash_when_closed' => $closed_units > 0,
				'petty_cash_balance' => $this->_my_pettycash_balance(),
				'total_returnable_units' => $total_units,
				'closed_units' => $closed_units,
			), $return_meta),
		));
	}

	/**
	 * POST return_items — { invoice_no, items:[{product_name_id, quantity}], confirm_petty_cash? }
	 */
	public function return_items()
	{
		$body = $this->_body();
		$invoice_no = trim((string)(isset($body['invoice_no']) ? $body['invoice_no'] : ''));
		$items = isset($body['items']) && is_array($body['items']) ? $body['items'] : array();
		$confirm_petty = !empty($body['confirm_petty_cash']);
		if ($invoice_no === '' || !count($items)) {
			$this->_json(array('success' => false, 'message' => 'invoice_no and items required'), 400);
		}
		list($order,) = $this->_assert_return_invoice_access($invoice_no);

		$returned = 0;
		$planned_refund = 0.0;
		$needs_confirm = false;

		foreach ($items as $item) {
			$product_name_id = (int)(isset($item['product_name_id']) ? $item['product_name_id'] : 0);
			$qty = (int)(isset($item['quantity']) ? $item['quantity'] : 0);
			if ($product_name_id <= 0 || $qty <= 0) continue;
			$units = $this->_returnable_units($invoice_no, $product_name_id);
			if (count($units) < $qty) {
				$this->_json(array('success' => false, 'message' => 'Return quantity exceeds sold quantity'), 409);
			}
			for ($i = 0; $i < $qty; $i++) {
				$unit = $units[$i];
				$tagged = $this->_product_closing_tagged(isset($unit['closing_id']) ? $unit['closing_id'] : null);
				if ($tagged && (float)$unit['sold_amount'] > 0) {
					$needs_confirm = true;
					$planned_refund += (float)$unit['sold_amount'];
				}
			}
		}

		if ($needs_confirm && !$confirm_petty) {
			$this->_json(array(
				'success' => false,
				'needs_petty_cash_confirm' => true,
				'refund_total' => round($planned_refund, 2),
				'petty_cash_balance' => $this->_my_pettycash_balance(),
				'message' => 'Some items were already included in a closed closing. Refund will be paid from your petty cash.',
			), 409);
		}

		if ($needs_confirm && $this->_my_pettycash_balance() < $planned_refund) {
			$this->_json(array(
				'success' => false,
				'message' => 'Not enough petty cash balance for this return',
				'refund_total' => round($planned_refund, 2),
				'petty_cash_balance' => $this->_my_pettycash_balance(),
			), 409);
		}

		$refund_total = 0.0;
		$this->db->trans_start();
		foreach ($items as $item) {
			$product_name_id = (int)(isset($item['product_name_id']) ? $item['product_name_id'] : 0);
			$qty = (int)(isset($item['quantity']) ? $item['quantity'] : 0);
			if ($product_name_id <= 0 || $qty <= 0) continue;
			$units = $this->_returnable_units($invoice_no, $product_name_id);
			for ($i = 0; $i < $qty; $i++) {
				$unit = $units[$i];
				$tagged = $this->_product_closing_tagged(isset($unit['closing_id']) ? $unit['closing_id'] : null);
				list($ok, $err) = $this->_return_one_unit($unit, $tagged);
				if (!$ok) {
					$this->db->trans_rollback();
					$this->_json(array('success' => false, 'message' => $err ? $err : 'Return failed'), 409);
				}
				$returned++;
				if ($tagged && (float)$unit['sold_amount'] > 0) {
					$refund_total += (float)$unit['sold_amount'];
				}
			}
		}
		$this->db->trans_complete();
		if (!$this->db->trans_status()) {
			$this->_json(array('success' => false, 'message' => 'Return failed'), 500);
		}

		$this->_json(array(
			'success' => true,
			'message' => $returned . ' item(s) returned',
			'returned' => $returned,
			'refund_total' => round($refund_total, 2),
			'invoice_no' => $invoice_no,
			'order_id' => (int)$order['order_id'],
		));
	}
}
