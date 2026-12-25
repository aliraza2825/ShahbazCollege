<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Accounts JSON API for React POS shell
 * Base: /index.php/accountsapi/{method}
 * Auth: same X-Pos-Token as Posapi / Inventoryapi
 */
class Accountsapi extends CI_Controller {

	private $current_user = null;
	private $access_row = null;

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
		$this->_access();
		if (!$this->_can_accounts() && !$this->_allows_own_petty_statement()) {
			$this->_json(array('success' => false, 'message' => 'No accounts access'), 403);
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

	private function _auth_user()
	{
		$token = isset($_SERVER['HTTP_X_POS_TOKEN']) ? $_SERVER['HTTP_X_POS_TOKEN'] : '';
		if ($token === '' && isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/Bearer\\s+(\\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
			$token = $m[1];
		}
		if ($token === '') $token = $this->input->get_request_header('X-Pos-Token', TRUE);
		if (!$token) return null;
		$row = $this->db->query('SELECT * FROM pos_api_tokens WHERE token = ? LIMIT 1', array($token))->row_array();
		if (!$row || strtotime($row['expires_at']) < time()) return null;
		return $this->db->query(
			'SELECT * FROM users WHERE user_id = ? AND status = ? LIMIT 1',
			array((int)$row['user_id'], '1')
		)->row_array();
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

	private function _actor_name()
	{
		$name = trim($this->current_user['first_name'] . ' ' . $this->current_user['last_name']);
		return $name !== '' ? $name : 'POS';
	}

	private function _can_accounts()
	{
		if ($this->_is_admin()) return true;
		$row = $this->_access();
		if (!$row) return false;
		$keys = array(
			'accounts_sidebar', 'account_details', 'campus_petty_cash',
			'chart_of_accounts', 'profit_distribution', 'advance_system',
			'loan_approval_accounts', 'dailyclosing', 'dailybankclosing',
			'closing_reconcile', 'misc_income', 'bank_reconciliation',
			'how_to_use', 'view_campus_closings',
		);
		foreach ($keys as $k) {
			if (!empty($row[$k])) return true;
		}
		return false;
	}

	/** Header petty-cash link: allow statement API without full accounts module access. */
	private function _allows_own_petty_statement()
	{
		if ($this->router->method !== 'petty_cash_statement') {
			return false;
		}
		$id = (int)$this->input->get('id');
		if ($id <= 0 || !$this->_table_exists('petty_cash_college_wise')) {
			return false;
		}
		$row = $this->db->query(
			'SELECT assign_to FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array($id)
		)->row_array();
		return $row && (int)$row['assign_to'] === (int)$this->current_user['user_id'];
	}

	private function _can_view_petty_cash_statement($id, $assign_to)
	{
		if ($this->_is_admin()) {
			return true;
		}
		if ((int)$assign_to === (int)$this->current_user['user_id']) {
			return true;
		}
		if (!$this->_section_allowed('campus_petty_cash')) {
			return false;
		}
		return $this->_can_access_account_id($id, 'petty_cash_users');
	}

	/** True if user may open a section (Admin always). Pass access column or array of OR columns. */
	private function _section_allowed($access)
	{
		if ($this->_is_admin()) return true;
		if ($access === null || $access === '') return false;
		if ($access === '__admin__') return false;
		$row = $this->_access();
		if (!$row) return false;
		if (is_array($access)) {
			foreach ($access as $k) {
				if ($k === '__admin__') continue;
				if (!empty($row[$k])) return true;
			}
			return false;
		}
		return !empty($row[$access]);
	}

	private function _assert_section($access)
	{
		if (!$this->_section_allowed($access)) {
			$this->_json(array('success' => false, 'message' => 'No permission for this accounts section'), 403);
		}
	}

	/** null = admin (all); array of string ids for non-admin */
	private function _access_id_list($field)
	{
		if ($this->_is_admin()) return null;
		$row = $this->_access();
		if (!$row || empty($row[$field])) return array();
		$ids = array();
		foreach (explode(',', $row[$field]) as $id) {
			$id = trim($id);
			if ($id !== '') $ids[] = $id;
		}
		return array_values(array_unique($ids));
	}

	private function _filter_by_ids($rows, $idField, $accessField)
	{
		$allowed = $this->_access_id_list($accessField);
		if ($allowed === null) return $rows;
		if (!count($allowed)) return array();
		$out = array();
		foreach ($rows as $row) {
			if (!isset($row[$idField])) continue;
			if (in_array((string)$row[$idField], $allowed, true)) {
				$out[] = $row;
			}
		}
		return $out;
	}

	private function _feature($field)
	{
		if ($this->_is_admin()) return true;
		$row = $this->_access();
		return $row && !empty($row[$field]);
	}

	private function _can_access_account_id($accountId, $accessField)
	{
		$allowed = $this->_access_id_list($accessField);
		if ($allowed === null) return true;
		return in_array((string)$accountId, $allowed, true);
	}

	private function _can_edit_account_id($accountId)
	{
		if (!$this->_feature('account_edit')) return false;
		if ($this->_is_admin()) return true;
		return $this->_can_access_account_id($accountId, 'allowed_cash_account_ids')
			|| $this->_can_access_account_id($accountId, 'allowed_bank_account_ids')
			|| $this->_can_access_account_id($accountId, 'manage_account_details_ids');
	}

	/** Save one uploaded field to uploads/; returns stored filename or ''. */
	private function _upload_named($fileKey, $filenamePrefix = 'proof_')
	{
		if (empty($_FILES[$fileKey]['name']) || !is_uploaded_file($_FILES[$fileKey]['tmp_name'])) {
			return '';
		}
		$ext = pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION);
		$filename = $filenamePrefix . date('YmdHis') . '_' . mt_rand(1000, 9999);
		if ($ext !== '') $filename .= '.' . preg_replace('/[^a-zA-Z0-9]/', '', $ext);
		$this->load->library('s3_direct_storage');
		$stored = $this->s3_direct_storage->put_uploaded_file($fileKey, 'uploads', $filename);
		return $stored === false ? '' : $stored;
	}

	/** Save multipart image/proof/record to uploads/; returns filename or '' */
	private function _upload_proof()
	{
		foreach (array('image', 'proof', 'record') as $key) {
			$stored = $this->_upload_named($key, 'proof_');
			if ($stored !== '') return $stored;
		}
		return '';
	}

	private function _ensure_loan_cash_given_voice_column()
	{
		if (!$this->_table_exists('loans')) return;
		if (!$this->_field_exists('loans', 'cash_given_voice')) {
			$this->db->query('ALTER TABLE `loans` ADD `cash_given_voice` VARCHAR(255) NULL DEFAULT NULL');
		}
	}

	private function _uploads_public_url($filename)
	{
		$file = trim((string)$filename);
		if ($file === '') return '';
		return rtrim(base_url(), '/') . '/uploads/' . ltrim($file, '/');
	}

	private function _parse_account_name($accountName)
	{
		$bank = '';
		$accountno = '';
		$name = (string)$accountName;
		$pos = strpos($name, '(');
		if ($pos !== false) {
			$bank = trim(substr($name, 0, $pos));
			$end = strpos($name, ')', $pos);
			if ($end !== false) {
				$accountno = trim(substr($name, $pos + 1, $end - $pos - 1));
			}
		} else {
			$bank = trim($name);
		}
		return array($bank, $accountno);
	}

	private function _table_exists($table)
	{
		return $this->db->table_exists($table);
	}

	private function _fy_range($from = null, $to = null)
	{
		if (!$from || !$to) {
			$year = (int)date('Y');
			if ((int)date('m') < 7) {
				$fromYear = $year - 1;
				$toYear = $year;
			} else {
				$fromYear = $year;
				$toYear = $year + 1;
			}
			$from = $fromYear . '-07-01';
			$to = $toYear . '-06-30';
		}
		return array($from, $to);
	}

	private function _money_row($title, $credit, $debit, $balance, $type, $group, $url = '', $opening = 0)
	{
		return array(
			'title' => $title,
			'opening' => (float)$opening,
			'credit' => (float)$credit,
			'debit' => (float)$debit,
			'balance' => (float)$balance,
			'type' => $type,
			'group' => $group,
			'url' => $url,
		);
	}

	private function _account_activity($accountId, $from, $to)
	{
		$activity = array('credit' => 0, 'debit' => 0);
		if (!$this->_table_exists('transactions_history')) return $activity;
		$row = $this->db->query(
			"SELECT
				SUM(CASE WHEN debit_credit = 'D' THEN amount ELSE 0 END) as credit_amount,
				SUM(CASE WHEN debit_credit = 'C' THEN amount ELSE 0 END) as debit_amount
			 FROM transactions_history
			 WHERE transaction_account_id = ?
			   AND created_at >= ?
			   AND created_at <= ?",
			array((int)$accountId, $from . ' 00:00:00', $to . ' 23:59:59')
		)->row_array();
		$activity['credit'] = (float)(isset($row['credit_amount']) ? $row['credit_amount'] : 0);
		$activity['debit'] = (float)(isset($row['debit_amount']) ? $row['debit_amount'] : 0);
		return $activity;
	}

	private function _account_opening_balance($accountId, $from)
	{
		if (!$this->_table_exists('transactions_history')) return 0;
		$row = $this->db->query(
			"SELECT
				SUM(CASE WHEN debit_credit = 'D' THEN amount ELSE 0 END) as debit_amount,
				SUM(CASE WHEN debit_credit = 'C' THEN amount ELSE 0 END) as credit_amount
			 FROM transactions_history
			 WHERE transaction_account_id = ?
			   AND created_at < ?",
			array((int)$accountId, $from . ' 00:00:00')
		)->row_array();
		return (float)(isset($row['debit_amount']) ? $row['debit_amount'] : 0)
			- (float)(isset($row['credit_amount']) ? $row['credit_amount'] : 0);
	}

	private function _bank_statement_balance_as_of($accountId, $to)
	{
		if (!$this->_table_exists('bank_reconciliation_statement')) {
			$activity = $this->_account_activity($accountId, '1970-01-01', $to);
			return $activity['credit'] - $activity['debit'];
		}
		$row = $this->db->query(
			"SELECT balance FROM bank_reconciliation_statement
			 WHERE account_id = ?
			   AND balance IS NOT NULL AND balance != ''
			   AND trans_date <= ?
			 ORDER BY trans_date DESC, id DESC LIMIT 1",
			array((int)$accountId, $to)
		)->row_array();
		if (!$row || !isset($row['balance'])) return 0;
		return (float)str_replace(',', '', $row['balance']);
	}

	private function _bank_statement_activity($accountId, $from, $to)
	{
		$activity = array('credit' => 0, 'debit' => 0);
		if (!$this->_table_exists('bank_reconciliation_statement')) return $activity;
		$rows = $this->db->query(
			"SELECT description, trans_date, credit, debit
			 FROM bank_reconciliation_statement
			 WHERE account_id = ? AND trans_date >= ? AND trans_date <= ?
			 GROUP BY description, trans_date, credit, debit",
			array((int)$accountId, $from, $to)
		)->result_array();
		foreach ($rows as $row) {
			$activity['credit'] += (float)str_replace(',', '', isset($row['credit']) ? $row['credit'] : 0);
			$activity['debit'] += (float)str_replace(',', '', isset($row['debit']) ? $row['debit'] : 0);
		}
		return $activity;
	}

	private function _petty_cash_balance_as_of($petty, $date)
	{
		$balance = (float)(isset($petty['opening_balance']) ? $petty['opening_balance'] : 0);
		$end = $date . ' 23:59:59';
		$givenDate = !empty($petty['given_date']) ? $petty['given_date'] : '1970-01-01';
		$assignTo = (int)$petty['assign_to'];
		$pettyId = (int)$petty['id'];

		if ($this->_table_exists('expenses')) {
			$row = $this->db->query(
				"SELECT SUM(amount) as amount FROM expenses
				 WHERE add_by_id = ?
				   AND actual_date >= ?
				   AND actual_date <= ?
				   AND paid_type = 'cash'
				   AND expense_id NOT IN (SELECT expense_id FROM bank_reconciliation_statement WHERE expense_id IS NOT NULL)",
				array($assignTo, $givenDate, $end)
			)->row_array();
			$balance -= (float)(isset($row['amount']) ? $row['amount'] : 0);
		}

		if ($this->_table_exists('cash_reversal')) {
			$row = $this->db->query(
				"SELECT SUM(cash_reversal.amount) as amount
				 FROM cash_reversal
				 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
				 WHERE expenses.add_by_id = ?
				   AND cash_reversal.created_at >= ?
				   AND cash_reversal.created_at <= ?",
				array($assignTo, $givenDate . ' 00:00:00', $end)
			)->row_array();
			$balance += (float)(isset($row['amount']) ? $row['amount'] : 0);
		}

		if ($this->_table_exists('petty_cash_history')) {
			$row = $this->db->query(
				"SELECT
					SUM(CASE WHEN debit_credit = 'D' THEN amount_given ELSE 0 END) as debit_amount,
					SUM(CASE WHEN debit_credit = 'C' THEN amount_given ELSE 0 END) as credit_amount
				 FROM petty_cash_history
				 WHERE transaction_pettycash_account = ?
				   AND created_at <= ?",
				array($pettyId, $end)
			)->row_array();
			$balance += (float)(isset($row['debit_amount']) ? $row['debit_amount'] : 0);
			$balance -= (float)(isset($row['credit_amount']) ? $row['credit_amount'] : 0);
		}

		return $balance;
	}

	private function _petty_cash_activity($petty, $from, $to)
	{
		$activity = array('credit' => 0, 'debit' => 0);
		$assignTo = (int)$petty['assign_to'];
		$pettyId = (int)$petty['id'];

		if ($this->_table_exists('petty_cash_history')) {
			$row = $this->db->query(
				"SELECT
					SUM(CASE WHEN debit_credit = 'D' THEN amount_given ELSE 0 END) as credit_amount,
					SUM(CASE WHEN debit_credit = 'C' THEN amount_given ELSE 0 END) as debit_amount
				 FROM petty_cash_history
				 WHERE transaction_pettycash_account = ?
				   AND created_at >= ? AND created_at <= ?",
				array($pettyId, $from . ' 00:00:00', $to . ' 23:59:59')
			)->row_array();
			$activity['credit'] += (float)(isset($row['credit_amount']) ? $row['credit_amount'] : 0);
			$activity['debit'] += (float)(isset($row['debit_amount']) ? $row['debit_amount'] : 0);
		}

		if ($this->_table_exists('expenses')) {
			$row = $this->db->query(
				"SELECT SUM(amount) as amount FROM expenses
				 WHERE add_by_id = ?
				   AND actual_date >= ? AND actual_date <= ?
				   AND paid_type = 'cash'
				   AND expense_id NOT IN (SELECT expense_id FROM bank_reconciliation_statement WHERE expense_id IS NOT NULL)",
				array($assignTo, $from . ' 00:00:00', $to . ' 23:59:59')
			)->row_array();
			$activity['debit'] += (float)(isset($row['amount']) ? $row['amount'] : 0);
		}

		if ($this->_table_exists('cash_reversal')) {
			$row = $this->db->query(
				"SELECT SUM(cash_reversal.amount) as amount
				 FROM cash_reversal
				 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
				 WHERE expenses.add_by_id = ?
				   AND cash_reversal.created_at >= ? AND cash_reversal.created_at <= ?",
				array($assignTo, $from . ' 00:00:00', $to . ' 23:59:59')
			)->row_array();
			$activity['credit'] += (float)(isset($row['amount']) ? $row['amount'] : 0);
		}

		return $activity;
	}

	/** Live balance as of end of today — matches petty statement closing for to_date=today. */
	private function _petty_live_balance($pettyId)
	{
		$petty = $this->db->query(
			'SELECT * FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array((int)$pettyId)
		)->row_array();
		if (!$petty) return 0;

		return round($this->_petty_cash_balance_as_of($petty, date('Y-m-d')), 2);
	}

	/** True when assign_to already has a different active petty cash float. */
	private function _user_has_active_petty_cash($assign_to, $exclude_id = 0)
	{
		$assign_to = (int)$assign_to;
		$exclude_id = (int)$exclude_id;
		if ($assign_to <= 0) {
			return false;
		}
		$sql = 'SELECT id FROM petty_cash_college_wise WHERE assign_to = ? AND petty_status = 1';
		$params = array($assign_to);
		if ($exclude_id > 0) {
			$sql .= ' AND id != ?';
			$params[] = $exclude_id;
		}
		$sql .= ' LIMIT 1';
		$row = $this->db->query($sql, $params)->row_array();
		return !empty($row);
	}

	/** Legacy pettycash_statement.php detail text for petty_cash_history rows. */
	private function _petty_history_detail($tran)
	{
		$text = '';
		$dc = isset($tran['debit_credit']) ? $tran['debit_credit'] : '';

		if ($dc === 'C' && !empty($tran['to_pettycash_id'])) {
			$text = 'Sent to Petty cash account ';
			$to = $this->db->query(
				"SELECT users.first_name, users.last_name
				 FROM petty_cash_college_wise
				 INNER JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 WHERE petty_cash_college_wise.id = ? LIMIT 1",
				array((int)$tran['to_pettycash_id'])
			)->row_array();
			if ($to) {
				$text .= trim($to['first_name'] . ' ' . $to['last_name']);
			}
		} elseif ($dc === 'C' && !empty($tran['to_account'])) {
			$text = 'Sent to main account ';
			$acc = $this->db->query(
				'SELECT account_title, account_name FROM accounts WHERE id = ? LIMIT 1',
				array((int)$tran['to_account'])
			)->row_array();
			if ($acc) {
				$text .= trim($acc['account_title'] . ' ' . $acc['account_name']);
			}
		} elseif ($dc === 'D' && !empty($tran['from_pettycash_id'])) {
			$text = 'Receive from Petty cash account ';
			$from = $this->db->query(
				"SELECT users.first_name, users.last_name
				 FROM petty_cash_college_wise
				 INNER JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 WHERE petty_cash_college_wise.id = ? LIMIT 1",
				array((int)$tran['from_pettycash_id'])
			)->row_array();
			if ($from) {
				$text .= trim($from['first_name'] . ' ' . $from['last_name']);
			}
		} elseif ($dc === 'D' && !empty($tran['from_account'])) {
			$text = 'Receive from main account ';
			$acc = $this->db->query(
				'SELECT account_title, account_name FROM accounts WHERE id = ? LIMIT 1',
				array((int)$tran['from_account'])
			)->row_array();
			if ($acc) {
				$text .= trim($acc['account_title'] . ' ' . $acc['account_name']);
			}
		} else {
			$text = 'receive from';
		}

		$reason = isset($tran['reason']) ? trim((string)$tran['reason']) : '';
		if ($reason !== '') {
			$text .= ' - ' . $reason;
		}

		return $text;
	}

	/** Legacy cashaccount_statement.php detail text for transactions_history rows. */
	private function _cash_transaction_detail($tran)
	{
		$text = '';
		$dc = isset($tran['debit_credit']) ? $tran['debit_credit'] : '';
		$reason = isset($tran['reason']) ? trim((string)$tran['reason']) : '';

		if ($dc === 'C' && !empty($tran['to_pettycash_id'])) {
			$text = 'Sent to Petty cash account ';
			$to = $this->db->query(
				"SELECT users.first_name, users.last_name
				 FROM petty_cash_college_wise
				 INNER JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 WHERE petty_cash_college_wise.id = ? LIMIT 1",
				array((int)$tran['to_pettycash_id'])
			)->row_array();
			if ($to) {
				$text .= trim($to['first_name'] . ' ' . $to['last_name']);
			}
			$text .= '  ' . $reason;
		} elseif ($dc === 'C' && !empty($tran['to_account_id'])) {
			$text = 'Sent to main account ';
			$acc = $this->db->query(
				'SELECT account_title, account_name FROM accounts WHERE id = ? LIMIT 1',
				array((int)$tran['to_account_id'])
			)->row_array();
			if ($acc) {
				$text .= trim($acc['account_title'] . ' ' . $acc['account_name']);
			}
			$text .= '  ' . $reason;
		} elseif ($dc === 'D' && !empty($tran['from_pettycash_id'])) {
			$text = 'Receive from Petty cash account ';
			$from = $this->db->query(
				"SELECT users.first_name, users.last_name
				 FROM petty_cash_college_wise
				 INNER JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 WHERE petty_cash_college_wise.id = ? LIMIT 1",
				array((int)$tran['from_pettycash_id'])
			)->row_array();
			if ($from) {
				$text .= trim($from['first_name'] . ' ' . $from['last_name']);
			}
			$text .= '  ' . $reason;
		} elseif ($dc === 'D' && !empty($tran['from_account_id'])) {
			$text = 'Receive from main account ';
			$acc = $this->db->query(
				'SELECT account_title, account_name FROM accounts WHERE id = ? LIMIT 1',
				array((int)$tran['from_account_id'])
			)->row_array();
			if ($acc) {
				$text .= trim($acc['account_title'] . ' ' . $acc['account_name']);
			}
			$text .= '  ' . $reason;
		} else {
			return $reason;
		}

		return $text;
	}

	private function _expense_head_name($category, $categories)
	{
		$current = $category;
		while (!empty($current['sub_of']) && isset($categories[$current['sub_of']])) {
			$current = $categories[$current['sub_of']];
		}
		return isset($current['name']) ? $current['name'] : 'Expense';
	}

	/**
	 * Build expense category tree with own + rolled-up totals for Chart of Accounts.
	 * Returns array of root nodes; each node has children[], own_amount, total_amount.
	 */
	private function _expense_category_tree($from, $to)
	{
		if (!$this->_table_exists('expense_category') || !$this->_table_exists('expenses')) {
			return array();
		}

		$categoryRows = $this->db->query(
			'SELECT expense_category_id, name, sub_of FROM expense_category ORDER BY name ASC'
		)->result_array();
		if (!count($categoryRows)) return array();

		$ownAmounts = array();
		$expenseRows = $this->db->query(
			"SELECT expense_category_id, SUM(amount) AS total_amount
			 FROM expenses
			 WHERE date >= ? AND date <= ? AND approved_status = 1
			   AND expense_category_id IS NOT NULL
			 GROUP BY expense_category_id",
			array($from, $to)
		)->result_array();
		foreach ($expenseRows as $er) {
			$cid = (int)$er['expense_category_id'];
			if ($cid <= 0) continue;
			$ownAmounts[$cid] = (float)$er['total_amount'];
		}

		$nodes = array();
		$childrenMap = array();
		foreach ($categoryRows as $cat) {
			$id = (int)$cat['expense_category_id'];
			$parent = isset($cat['sub_of']) && $cat['sub_of'] !== null && $cat['sub_of'] !== ''
				? (int)$cat['sub_of']
				: 0;
			$nodes[$id] = array(
				'expense_category_id' => $id,
				'name' => isset($cat['name']) ? $cat['name'] : ('Category #' . $id),
				'sub_of' => $parent > 0 ? $parent : null,
				'own_amount' => isset($ownAmounts[$id]) ? $ownAmounts[$id] : 0.0,
				'total_amount' => 0.0,
				'children' => array(),
			);
			if (!isset($childrenMap[$parent])) $childrenMap[$parent] = array();
			$childrenMap[$parent][] = $id;
		}

		$build = null;
		$build = function ($id) use (&$build, &$nodes, $childrenMap) {
			$node = $nodes[$id];
			$total = (float)$node['own_amount'];
			$kids = isset($childrenMap[$id]) ? $childrenMap[$id] : array();
			$childNodes = array();
			foreach ($kids as $kidId) {
				if (!isset($nodes[$kidId])) continue;
				$child = $build($kidId);
				// Keep child if it (or any descendant) has activity
				if ($child['total_amount'] > 0 || count($child['children']) > 0) {
					$childNodes[] = $child;
					$total += (float)$child['total_amount'];
				}
			}
			// Sort children by name
			usort($childNodes, function ($a, $b) {
				return strcasecmp($a['name'], $b['name']);
			});
			$node['children'] = $childNodes;
			$node['total_amount'] = $total;
			$node['has_children'] = count($childNodes) > 0;
			return $node;
		};

		$roots = isset($childrenMap[0]) ? $childrenMap[0] : array();
		// Also treat orphan parents (sub_of pointing to missing id) as roots
		foreach ($nodes as $id => $n) {
			$parent = $n['sub_of'] ? (int)$n['sub_of'] : 0;
			if ($parent > 0 && !isset($nodes[$parent]) && !in_array($id, $roots, true)) {
				$roots[] = $id;
			}
		}

		$tree = array();
		foreach ($roots as $rid) {
			if (!isset($nodes[$rid])) continue;
			$node = $build($rid);
			if ($node['total_amount'] <= 0 && !count($node['children'])) continue;
			$tree[] = $node;
		}
		usort($tree, function ($a, $b) {
			return strcasecmp($a['name'], $b['name']);
		});
		return $tree;
	}

	private function _section_defs()
	{
		return array(
			array('key' => 'how_to_use', 'label' => 'How To Use', 'access' => 'how_to_use'),
			array('key' => 'account_details', 'label' => 'Accounts', 'access' => 'account_details'),
			array('key' => 'chart_of_accounts', 'label' => 'Chart of Accounts', 'access' => 'chart_of_accounts'),
			array('key' => 'profit_distribution', 'label' => 'Profit Distribution Campus Wise', 'access' => 'profit_distribution'),
			array('key' => 'campus_petty_cash', 'label' => 'Campus PettyCash', 'access' => 'campus_petty_cash'),
			array('key' => 'advance_system', 'label' => 'Advance System', 'access' => 'advance_system'),
			array('key' => 'loan_approval_accounts', 'label' => 'Loans Approval Accounts', 'access' => 'loan_approval_accounts'),
			array(
				'key' => 'dailyclosing',
				'label' => 'Daily Closings',
				'access' => array('dailyclosing', 'dailybankclosing', 'view_campus_closings'),
			),
			array('key' => 'closing_reconcile', 'label' => 'Closings conciliation', 'access' => 'closing_reconcile'),
			array('key' => 'misc_income', 'label' => 'Miscellaneous Income', 'access' => 'misc_income'),
			array('key' => 'bank_reconciliation', 'label' => 'Statement Reconciliation', 'access' => 'bank_reconciliation'),
			array('key' => 'paypro_settlements', 'label' => 'PayPro Statement Reconciliation', 'access' => 'bank_reconciliation'),
			array('key' => 'paypro_untagged', 'label' => 'Untagged Paypro Entries', 'access' => 'bank_reconciliation'),
			array('key' => 'paypro_transactions', 'label' => 'PayPro Transactions', 'access' => 'bank_reconciliation'),
			array('key' => 'day_closing_report', 'label' => 'Day Closing', 'access' => 'bank_reconciliation'),
			array('key' => 'bulk_fee_meta', 'label' => 'Add Bulk Student Payments', 'access' => '__admin__'),
		);
	}

	/* ===================== Public endpoints ===================== */

	public function meta()
	{
		$access = $this->_access();
		$sections = array();
		foreach ($this->_section_defs() as $def) {
			$enabled = $this->_section_allowed($def['access']);
			$sections[] = array(
				'key' => $def['key'],
				'label' => $def['label'],
				'enabled' => (bool)$enabled,
			);
		}

		$this->_json(array(
			'success' => true,
			'can_add_account' => $this->_feature('account_add_account'),
			'can_funds_transfer' => $this->_feature('account_funds_transfer'),
			'can_edit_account' => $this->_feature('account_edit'),
			'can_petty' => $this->_is_admin() || !empty($access['campus_petty_cash']),
			'is_admin' => $this->_is_admin(),
			'sections' => $sections,
		));
	}

	/**
	 * SPA Accounts Board — aggregated KPIs / closings pipeline / attention queues.
	 * GET dashboard?date=YYYY-MM-DD
	 */
	public function dashboard()
	{
		$date = $this->input->get('date');
		if (!$date) $date = date('Y-m-d');
		$limit = 12;

		$flags = $this->_closing_flags();
		$persons = $this->_closing_persons_rows(true);
		$campus_last_closings = $this->_campus_last_closings();
		$campus_last_verified = $this->_campus_last_verified();

		$open_count = 0;
		$partial_count = 0;
		$closed_count = 0;
		$verified_today = 0;
		$unverified_today = 0;
		$open_amount = 0.0;
		$partial_amount = 0.0;
		$verified_today_amount = 0.0;
		$closed_amount = 0.0;
		$can_close_count = 0;
		$campus_closings = array();
		$attention_open = array();
		$attention_partial = array();

		foreach ($persons as $row) {
			$campus_id = (int)$row['campus_id'];
			$campus_name = isset($row['campus_name']) ? $row['campus_name'] : '';
			$closed = $this->_closing_for_date($campus_id, $date);
			$next_close = $this->_next_close_date($campus_id, $campus_last_closings);
			$sequential_close_ok = ($next_close === null || $date === $next_close);

			if ($closed) {
				$close_type = isset($closed['close_type']) ? (string)$closed['close_type'] : '0';
				$txn = isset($closed['transaction_no']) ? $closed['transaction_no'] : null;
				$checked = isset($closed['checked_by']) ? $closed['checked_by'] : null;
				$status_label = $this->_closing_status_label(true, $close_type, $txn);
				$accounts_status = $this->_accounts_status_label(true, $checked);
				$amt = (float)$closed['closed_amount'];
				$closed_amount += $amt;
				if ($status_label === 'PARTIALLY_CLOSED') {
					$partial_count++;
					$partial_amount += $amt;
					if (count($attention_partial) < $limit) {
						$attention_partial[] = array(
							'campus_id' => $campus_id,
							'campus_name' => $campus_name,
							'closing_id' => (int)$closed['id'],
							'closing_amount' => $amt,
							'status_label' => $status_label,
							'accounts_status' => $accounts_status,
							'detail' => 'Bank / PayPro details missing',
						);
					}
				} else {
					$closed_count++;
				}
				if ($accounts_status === 'Verified') {
					$verified_today++;
					$verified_today_amount += $amt;
				} else {
					$unverified_today++;
				}
				$campus_closings[] = array(
					'campus_id' => $campus_id,
					'campus_name' => $campus_name,
					'closed' => true,
					'closing_amount' => $amt,
					'status_label' => $status_label,
					'accounts_status' => $accounts_status,
					'close_type' => $close_type,
					'next_close_date' => $next_close,
				);
			} else {
				$bundle = $this->_campus_closing_bundle($campus_id, $date);
				$amt = (float)$bundle['total'];
				$open_count++;
				$open_amount += $amt;
				$can_close = $sequential_close_ok && (
					!empty($flags['can_dailyclosing']) || !empty($flags['can_dailybankclosing'])
				);
				if ($can_close) $can_close_count++;
				if (count($attention_open) < $limit) {
					$attention_open[] = array(
						'campus_id' => $campus_id,
						'campus_name' => $campus_name,
						'closing_amount' => $amt,
						'status_label' => 'OPEN',
						'accounts_status' => null,
						'can_close' => $can_close,
						'next_close_date' => $next_close,
						'detail' => $can_close
							? ('Ready to close · ' . number_format($amt, 0))
							: ('Waiting · next ' . ($next_close ? $next_close : '—')),
					);
				}
				$campus_closings[] = array(
					'campus_id' => $campus_id,
					'campus_name' => $campus_name,
					'closed' => false,
					'closing_amount' => $amt,
					'status_label' => 'OPEN',
					'accounts_status' => null,
					'close_type' => '0',
					'next_close_date' => $next_close,
					'breakdown' => array(
						'fees' => $bundle['fee_amount'],
						'sales' => $bundle['sale_amount'],
						'asset_sales' => $bundle['asset_amount'],
						'loans' => $bundle['loan_amount'],
						'pos' => $bundle['pos_amount'],
					),
				);
			}
		}

		usort($campus_closings, function ($a, $b) {
			return strcmp(isset($a['campus_name']) ? $a['campus_name'] : '', isset($b['campus_name']) ? $b['campus_name'] : '');
		});

		/* Pending verify across unverified closings (not only today) */
		$pending_verify = array();
		$pending_verify_count = 0;
		$pending_verify_amount = 0.0;
		$can_verify_count = 0;
		if ($this->_table_exists('closing_perday')) {
			$unverifiedWhere = "(checked_by IS NULL OR checked_by = '' OR checked_by = '0' OR UPPER(checked_by) = 'NULL')";
			$cntRow = $this->db->query(
				"SELECT COUNT(*) AS cnt,
					COALESCE(SUM(COALESCE(receivable_amount, closed_amount)), 0) AS amt
				 FROM closing_perday WHERE $unverifiedWhere"
			)->row_array();
			$pending_verify_count = (int)(isset($cntRow['cnt']) ? $cntRow['cnt'] : 0);
			$pending_verify_amount = (float)(isset($cntRow['amt']) ? $cntRow['amt'] : 0);

			$pvRows = $this->db->query(
				"SELECT closing_perday.*, campuses.campus_name
				 FROM closing_perday
				 LEFT JOIN campuses ON campuses.campus_id = closing_perday.campus_id
				 WHERE (closing_perday.checked_by IS NULL
				 	OR closing_perday.checked_by = ''
				 	OR closing_perday.checked_by = '0'
				 	OR UPPER(closing_perday.checked_by) = 'NULL')
				 ORDER BY closing_perday.id DESC
				 LIMIT 80"
			)->result_array();
			foreach ($pvRows as $r) {
				$amt = isset($r['receivable_amount']) ? (float)$r['receivable_amount'] : (float)$r['closed_amount'];
				$closing_date = sprintf(
					'%04d-%02d-%02d',
					(int)$r['for_year'],
					(int)$r['for_month'],
					(int)$r['for_day']
				);
				$close_type = isset($r['close_type']) ? (string)$r['close_type'] : '2';
				$img = isset($r['partialy_closed_image']) ? $r['partialy_closed_image'] : '';
				$next_verify = $this->_next_verify_date((int)$r['campus_id'], $campus_last_verified);
				$sequential_ok = ($next_verify === null || $closing_date === $next_verify);
				$can_verify_cash = $close_type === '2' && $sequential_ok;
				$can_verify_bank = $close_type === '1' && $img !== '' && $sequential_ok;
				if ($can_verify_cash || $can_verify_bank) $can_verify_count++;
				if (count($pending_verify) < $limit) {
					if ($close_type === '1') $typeLabel = 'Bank';
					elseif ($close_type === '3') $typeLabel = 'PayPro';
					else $typeLabel = 'Cash';
					$pending_verify[] = array(
						'id' => (int)$r['id'],
						'campus_id' => (int)$r['campus_id'],
						'campus_name' => isset($r['campus_name']) ? $r['campus_name'] : '',
						'closing_date' => $closing_date,
						'closed_amount' => $amt,
						'close_type_label' => $typeLabel,
						'can_verify' => ($can_verify_cash || $can_verify_bank),
						'detail' => $typeLabel . ' · ' . $closing_date . ' · ' . number_format($amt, 0),
					);
				}
			}
		}

		/* Cash / bank account balances */
		$cash_accounts = array();
		$cash_total = 0.0;
		$bank_total = 0.0;
		$cash_count = 0;
		$bank_count = 0;
		$accRows = $this->db->query('SELECT * FROM accounts ORDER BY type ASC, id ASC')->result_array();
		$cashFiltered = $this->_filter_by_ids(
			array_values(array_filter($accRows, function ($r) { return (int)$r['type'] === 0; })),
			'id',
			'allowed_cash_account_ids'
		);
		foreach ($cashFiltered as $row) {
			$amt = (float)$row['amount'];
			$cash_total += $amt;
			$cash_count++;
			$row = $this->_account_display_fields($row);
			if (count($cash_accounts) < 8) {
				$cash_accounts[] = array(
					'id' => (int)$row['id'],
					'label' => isset($row['label']) ? $row['label'] : $row['account_title'],
					'amount' => $amt,
					'account_limit' => (float)$row['account_limit'],
				);
			}
		}
		foreach ($accRows as $row) {
			if ((int)$row['type'] === 0) continue;
			$bank_total += (float)$row['amount'];
			$bank_count++;
		}

		/* Petty floats */
		$petty_total = 0.0;
		$petty_active = 0;
		$low_petty = array();
		$pettyRows = $this->db->query(
			"SELECT petty_cash_college_wise.*, campuses.campus_name,
					CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS assign_to_name
			 FROM petty_cash_college_wise
			 LEFT JOIN campuses ON campuses.campus_id = petty_cash_college_wise.campus_id
			 LEFT JOIN users ON users.user_id = petty_cash_college_wise.assign_to
			 WHERE petty_cash_college_wise.petty_status = 1
			 ORDER BY campuses.campus_name ASC"
		)->result_array();
		$pettyRows = $this->_filter_by_ids($pettyRows, 'id', 'petty_cash_users');
		foreach ($pettyRows as $p) {
			$petty_active++;
			$live = $this->_petty_live_balance($p['id']);
			$petty_total += $live;
			$rule = (float)$p['amount'];
			$need = $rule - (float)$p['remaining_amount'];
			if (($live < ($rule * 0.25) || $need > 0) && count($low_petty) < $limit) {
				$low_petty[] = array(
					'id' => (int)$p['id'],
					'campus_name' => isset($p['campus_name']) ? $p['campus_name'] : '',
					'assign_to_name' => trim(isset($p['assign_to_name']) ? $p['assign_to_name'] : ''),
					'live_balance' => $live,
					'rule_amount' => $rule,
					'detail' => trim((isset($p['assign_to_name']) ? $p['assign_to_name'] : '') . ' · bal ' . number_format($live, 0)),
				);
			}
		}

		/* Loans queue */
		$loans_pending = 0;
		$loans_attention = array();
		if ($this->_table_exists('loans')) {
			$loanCnt = $this->db->query(
				"SELECT COUNT(*) AS cnt FROM loans WHERE status = 1 AND cash_given IS NULL"
			)->row_array();
			$loans_pending = (int)(isset($loanCnt['cnt']) ? $loanCnt['cnt'] : 0);
			$loanRows = $this->db->query(
				"SELECT loans.id, loans.amount_applied, loans.amount_approved,
						CONCAT(users.first_name,' ',users.last_name) AS staff_name,
						campuses.campus_name
				 FROM loans
				 INNER JOIN users ON loans.user_id = users.user_id
				 LEFT JOIN campuses ON campuses.campus_id = users.campus_id
				 WHERE loans.status = 1 AND loans.cash_given IS NULL
				 ORDER BY loans.id DESC
				 LIMIT 12"
			)->result_array();
			foreach ($loanRows as $lr) {
				if (count($loans_attention) >= 6) break;
				$amt = isset($lr['amount_approved']) && $lr['amount_approved'] !== null && $lr['amount_approved'] !== ''
					? (float)$lr['amount_approved']
					: (isset($lr['amount_applied']) ? (float)$lr['amount_applied'] : 0);
				$loans_attention[] = array(
					'id' => (int)$lr['id'],
					'staff_name' => isset($lr['staff_name']) ? $lr['staff_name'] : '',
					'campus_name' => isset($lr['campus_name']) ? $lr['campus_name'] : '',
					'amount' => $amt,
					'detail' => trim((isset($lr['staff_name']) ? $lr['staff_name'] : '') . ' · ' . number_format($amt, 0)),
				);
			}
		}

		/* Untagged bank (month-to-date — column heuristics for dashboard speed) */
		$untagged_bank = 0;
		if ($this->_table_exists('bank_reconciliation_statement')) {
			$fromMonth = date('Y-m-01', strtotime($date));
			$cnt = $this->db->query(
				"SELECT COUNT(*) AS cnt FROM bank_reconciliation_statement
				 WHERE trans_date >= ? AND trans_date <= ?
				   AND IFNULL(expense_id, 0) = 0
				   AND (salary_expense_ids IS NULL OR salary_expense_ids = '' OR salary_expense_ids = '0')
				   AND IFNULL(closing_id, 0) = 0
				   AND IFNULL(bank_transfer_id, 0) = 0
				   AND IFNULL(paypro_id, 0) = 0
				   AND IFNULL(statement_id, 0) = 0
				   AND IFNULL(is_council_fee, 0) = 0
				   AND IFNULL(profit_distribution_id, 0) = 0
				   AND IFNULL(loan_id, 0) = 0
				   AND IFNULL(reversal_payroll_trans_id, 0) = 0
				   AND IFNULL(related_to, 0) = 0",
				array($fromMonth, $date)
			)->row_array();
			$untagged_bank = (int)(isset($cnt['cnt']) ? $cnt['cnt'] : 0);
		}

		$untagged_paypro = 0;
		if ($this->_table_exists('students_payments')) {
			$cnt = $this->db->query(
				"SELECT COUNT(*) AS cnt FROM students_payments
				 WHERE transaction_status = 'PAID' AND settlement_id IS NULL"
			)->row_array();
			$untagged_paypro = (int)(isset($cnt['cnt']) ? $cnt['cnt'] : 0);
		}

		$total_actions = $open_count + $partial_count + $pending_verify_count + $loans_pending
			+ ($untagged_bank > 0 ? 1 : 0) + ($untagged_paypro > 0 ? 1 : 0);

		$this->_json(array(
			'success' => true,
			'data' => array(
				'date' => $date,
				'total_actions' => $total_actions,
				'stats' => array(
					'cash_total' => $cash_total,
					'cash_accounts_count' => $cash_count,
					'bank_total' => $bank_total,
					'bank_accounts_count' => $bank_count,
					'petty_total' => $petty_total,
					'petty_active_count' => $petty_active,
					'open_closings_count' => $open_count,
					'open_closings_amount' => $open_amount,
					'partial_closings_count' => $partial_count,
					'partial_closings_amount' => $partial_amount,
					'closed_today_count' => $closed_count + $partial_count,
					'closed_today_amount' => $closed_amount,
					'pending_verify_count' => $pending_verify_count,
					'pending_verify_amount' => $pending_verify_amount,
					'verified_today_count' => $verified_today,
					'verified_today_amount' => $verified_today_amount,
					'loans_pending_count' => $loans_pending,
					'untagged_bank_count' => $untagged_bank,
					'untagged_paypro_count' => $untagged_paypro,
				),
				'counts' => array(
					'open' => $open_count,
					'partial' => $partial_count,
					'closed' => $closed_count,
					'unverified_today' => $unverified_today,
					'verified_today' => $verified_today,
					'can_close' => $can_close_count,
					'can_verify' => $can_verify_count,
					'pending_verify' => $pending_verify_count,
					'loans' => $loans_pending,
					'untagged_bank' => $untagged_bank,
					'untagged_paypro' => $untagged_paypro,
					'low_petty' => count($low_petty),
				),
				'amounts' => array(
					'open' => $open_amount,
					'partial' => $partial_amount,
					'pending_verify' => $pending_verify_amount,
					'verified_today' => $verified_today_amount,
				),
				'campus_closings' => $campus_closings,
				'cash_accounts' => $cash_accounts,
				'attention' => array(
					'open_closings' => $attention_open,
					'partial_closings' => $attention_partial,
					'pending_verify' => $pending_verify,
					'low_petty' => $low_petty,
					'loans' => $loans_attention,
				),
				'flags' => $flags,
			),
		));
	}

	public function cash_accounts()
	{
		$this->_assert_section('account_details');
		$managedIds = $this->_access_id_list('manage_account_details_ids');
		if ($managedIds !== null && count($managedIds)) {
			// The dedicated Account Details scope may contain cash or bank accounts.
			$rows = $this->db->query('SELECT * FROM accounts ORDER BY type ASC, id ASC')->result_array();
			$rows = $this->_filter_by_ids($rows, 'id', 'manage_account_details_ids');
		} else {
			// Keep existing users on the legacy cash-account scope until an admin assigns
			// the new Manage Account Details list.
			$rows = $this->db->query('SELECT * FROM accounts WHERE type = 0 ORDER BY id ASC')->result_array();
			$rows = $this->_filter_by_ids($rows, 'id', 'allowed_cash_account_ids');
		}

		$out = array();
		foreach ($rows as $row) {
			list($bank, $accountno) = $this->_parse_account_name(isset($row['account_name']) ? $row['account_name'] : '');
			$amount = (float)$row['amount'];
			$limit = (float)$row['account_limit'];
			$shiftable = $amount > $limit ? ($amount - $limit) : 0;
			$row = $this->_account_display_fields($row);
			$row['shiftable_amount'] = $shiftable;
			$out[] = $row;
		}

		$this->_json(array('success' => true, 'accounts' => $out));
	}

	public function transfer_targets()
	{
		$this->_assert_section('account_details');
		$accounts = $this->db->query(
			'SELECT * FROM accounts ORDER BY account_title ASC, id ASC'
		)->result_array();
		$accounts = $this->_filter_by_ids($accounts, 'id', 'funds_transfer_account_ids');
		$accountsOut = array();
		foreach ($accounts as $row) $accountsOut[] = $this->_account_display_fields($row);

		$petty = $this->db->query(
			"SELECT petty_cash_college_wise.*, campuses.campus_name,
					users.first_name, users.last_name, designations.designation_name,
					CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS assign_to_name
			 FROM petty_cash_college_wise
			 LEFT JOIN campuses ON campuses.campus_id = petty_cash_college_wise.campus_id
			 LEFT JOIN users ON users.user_id = petty_cash_college_wise.assign_to
			 LEFT JOIN designations ON designations.designation_id = users.designation_id
			 WHERE petty_cash_college_wise.petty_status = 1
			 ORDER BY campuses.campus_name ASC"
		)->result_array();
		$petty = $this->_filter_by_ids($petty, 'id', 'account_details_pettycash_ids');
		foreach ($petty as &$p) {
			$user = trim(isset($p['assign_to_name']) ? $p['assign_to_name'] : (trim((isset($p['first_name']) ? $p['first_name'] : '') . ' ' . (isset($p['last_name']) ? $p['last_name'] : ''))));
			$campus = isset($p['campus_name']) ? trim($p['campus_name']) : '';
			$bits = array();
			if ($user !== '') $bits[] = $user;
			if ($campus !== '') $bits[] = $campus;
			$p['label'] = count($bits) ? implode(' · ', $bits) : ('Petty #' . $p['id']);
		}
		unset($p);

		$this->_json(array(
			'success' => true,
			'accounts' => $accountsOut,
			'petty_cash' => $petty,
		));
	}

	public function add_account()
	{
		$this->_assert_section('account_details');
		if (!$this->_feature('account_add_account')) {
			$this->_json(array('success' => false, 'message' => 'No permission to add accounts'), 403);
		}
		$b = $this->_body();
		$bank = isset($b['bank']) ? trim($b['bank']) : '';
		$title = isset($b['title']) ? trim($b['title']) : '';
		$accountno = isset($b['accountno']) ? trim($b['accountno']) : '';
		$amount = isset($b['amount']) ? (float)$b['amount'] : 0;
		$amount_limit = isset($b['amount_limit']) ? (float)$b['amount_limit'] : 0;
		$taxable = isset($b['taxable']) ? (int)$b['taxable'] : (isset($b['account_taxable']) ? (int)$b['account_taxable'] : 1);
		$for_closing = isset($b['for_closing']) ? (int)$b['for_closing'] : 1;
		// SPA cash accounts: default type 0 (legacy add_account hardcoded 1 is a bug)
		$type = isset($b['type']) ? (int)$b['type'] : (isset($b['account_type']) ? (int)$b['account_type'] : 0);

		if ($bank === '' || $title === '') {
			$this->_json(array('success' => false, 'message' => 'bank and title required'), 422);
		}

		$account_name = $bank . ' (' . $accountno . ')';
		$this->db->query(
			'INSERT INTO accounts (account_name, account_title, amount, type, taxable, for_closing, account_limit)
			 VALUES (?, ?, ?, ?, ?, ?, ?)',
			array($account_name, $title, $amount, $type, $taxable, $for_closing, $amount_limit)
		);
		$id = (int)$this->db->insert_id();

		$this->_json(array('success' => true, 'id' => $id, 'message' => 'Account added'));
	}

	public function edit_account()
	{
		$this->_assert_section('account_details');
		$b = $this->_body();
		$id = isset($b['daccount_id']) ? (int)$b['daccount_id'] : (isset($b['id']) ? (int)$b['id'] : 0);
		if ($id <= 0) {
			$this->_json(array('success' => false, 'message' => 'daccount_id required'), 422);
		}
		if (!$this->_can_edit_account_id($id)) {
			$this->_json(array('success' => false, 'message' => 'No permission to edit this account'), 403);
		}

		$bank = isset($b['bank']) ? trim($b['bank']) : '';
		$title = isset($b['title']) ? trim($b['title']) : '';
		$accountno = isset($b['accountno']) ? trim($b['accountno']) : '';
		$amount_limit = isset($b['amount_limit']) ? (float)$b['amount_limit'] : 0;
		$type = isset($b['type']) ? (int)$b['type'] : (isset($b['account_type']) ? (int)$b['account_type'] : 0);
		$taxable = isset($b['taxable']) ? (int)$b['taxable'] : (isset($b['account_taxable']) ? (int)$b['account_taxable'] : 1);
		$for_closing = isset($b['for_closing']) ? (int)$b['for_closing'] : 1;

		$account_name = $bank . ' (' . $accountno . ')';
		// No amount update (matches legacy Accounts::edit)
		$this->db->query(
			'UPDATE accounts
			 SET account_name = ?, account_title = ?, account_limit = ?, type = ?, taxable = ?, for_closing = ?
			 WHERE id = ?',
			array($account_name, $title, $amount_limit, $type, $taxable, $for_closing, $id)
		);

		$this->_json(array('success' => true, 'message' => 'Account updated'));
	}

	public function transfer_funds()
	{
		$this->_assert_section('account_details');
		if (!$this->_feature('account_funds_transfer')) {
			$this->_json(array('success' => false, 'message' => 'No permission to transfer funds'), 403);
		}
		$b = $this->_body();
		$petty_account = isset($b['petty_account']) ? (string)$b['petty_account'] : '0';
		$from = isset($b['from_account']) ? (int)$b['from_account'] : 0;
		$to = isset($b['to_account']) ? (int)$b['to_account'] : 0;
		$pettyid = isset($b['petty_account_id']) ? (int)$b['petty_account_id'] : 0;
		$accountamount = isset($b['sentamount']) ? (float)$b['sentamount'] : 0;
		$trasfer_reason = isset($b['trasfer_reason']) ? trim($b['trasfer_reason']) : '';

		if ($from <= 0 || $accountamount <= 0) {
			$this->_json(array('success' => false, 'message' => 'from_account and sentamount required'), 422);
		}

		$fromRow = $this->db->query('SELECT * FROM accounts WHERE id = ? LIMIT 1', array($from))->row_array();
		if (!$fromRow) {
			$this->_json(array('success' => false, 'message' => 'From account not found'), 404);
		}
		$managedIds = $this->_access_id_list('manage_account_details_ids');
		if ($managedIds !== null && count($managedIds) && !$this->_can_access_account_id($from, 'manage_account_details_ids')) {
			$this->_json(array('success' => false, 'message' => 'No access to selected from account'), 403);
		}
		$available = (float)$fromRow['amount'];
		if ($accountamount > $available + 0.00001) {
			$this->_json(array(
				'success' => false,
				'message' => 'Amount exceeds available balance (' . number_format($available, 2) . ')',
				'available' => $available,
			), 422);
		}

		if ($petty_account === '0') {
			if ($to <= 0) {
				$this->_json(array('success' => false, 'message' => 'to_account required'), 422);
			}
			if (!$this->_can_access_account_id($to, 'funds_transfer_account_ids')) {
				$this->_json(array('success' => false, 'message' => 'Invalid to account selected'), 403);
			}
		} else {
			if ($pettyid <= 0) {
				$this->_json(array('success' => false, 'message' => 'petty_account_id required'), 422);
			}
			if (!$this->_can_access_account_id($pettyid, 'account_details_pettycash_ids')) {
				$this->_json(array('success' => false, 'message' => 'Invalid petty cash account selected'), 403);
			}
		}

		$image = '';
		if (!empty($b['proof_image'])) {
			$image = basename((string)$b['proof_image']);
		} else {
			$image = $this->_upload_proof();
		}

		$actor = $this->_actor_name();
		$now = date('Y-m-d H:i:s');

		if ($petty_account === '0') {
			$this->db->query('UPDATE accounts SET amount = amount + ? WHERE id = ?', array($accountamount, $to));
			$this->db->query('UPDATE accounts SET amount = amount - ? WHERE id = ?', array($accountamount, $from));

			$this->db->query(
				"INSERT INTO transactions_history
				 (from_account_id, to_account_id, transaction_account_id, amount, debit_credit, transaction_by, reason, proof_image, created_at)
				 VALUES (?, ?, ?, ?, 'C', ?, ?, ?, ?)",
				array($from, $to, $from, $accountamount, $actor, 'Funds Transfer ' . $trasfer_reason, $image, $now)
			);
			$this->db->query(
				"INSERT INTO transactions_history
				 (from_account_id, to_account_id, transaction_account_id, amount, debit_credit, transaction_by, reason, proof_image, created_at)
				 VALUES (?, ?, ?, ?, 'D', ?, ?, ?, ?)",
				array($from, $to, $to, $accountamount, $actor, 'Funds Receive ' . $trasfer_reason, $image, $now)
			);
		} else {
			$this->db->query('UPDATE accounts SET amount = amount - ? WHERE id = ?', array($accountamount, $from));

			$this->db->query(
				"INSERT INTO transactions_history
				 (from_account_id, to_pettycash_id, transaction_account_id, amount, debit_credit, transaction_by, reason, proof_image, created_at)
				 VALUES (?, ?, ?, ?, 'C', ?, ?, ?, ?)",
				array($from, $pettyid, $from, $accountamount, $actor, 'Funds Transfer ' . $trasfer_reason, $image, $now)
			);

			$this->db->query(
				'UPDATE petty_cash_college_wise SET remaining_amount = remaining_amount + ? WHERE id = ?',
				array($accountamount, $pettyid)
			);

			$this->db->query(
				"INSERT INTO petty_cash_history
				 (debit_credit, amount_given, from_account, to_pettycash_id, transaction_pettycash_account, status, reason, proof_image, transaction_by, created_at)
				 VALUES ('D', ?, ?, ?, ?, '1', ?, ?, ?, ?)",
				array($accountamount, $from, $pettyid, $pettyid, $trasfer_reason, $image, $actor, $now)
			);
		}

		$this->_json(array('success' => true, 'message' => 'Funds transferred', 'proof_image' => $image));
	}

	public function cash_statement()
	{
		$this->_assert_section('account_details');
		$account_id = (int)$this->input->get('account_id');
		$from_date = $this->input->get('from_date');
		$to_date = $this->input->get('to_date');
		if ($account_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'account_id required'), 422);
		}
		if (!$from_date) $from_date = date('Y-m-01');
		if (!$to_date) $to_date = date('Y-m-d');

		if (!$this->_is_admin()
			&& !$this->_can_access_account_id($account_id, 'allowed_cash_account_ids')
			&& !$this->_can_access_account_id($account_id, 'allowed_bank_account_ids')
			&& !$this->_can_access_account_id($account_id, 'funds_transfer_account_ids')
			&& !$this->_can_access_account_id($account_id, 'manage_account_details_ids')
		) {
			$this->_json(array('success' => false, 'message' => 'No access to this account'), 403);
		}

		$account = $this->db->query('SELECT * FROM accounts WHERE id = ? LIMIT 1', array($account_id))->row_array();
		if (!$account) {
			$this->_json(array('success' => false, 'message' => 'Account not found'), 404);
		}

		$before = $this->db->query(
			"SELECT * FROM transactions_history
			 WHERE transaction_account_id = ?
			   AND created_at < ?
			 ORDER BY created_at ASC, id ASC",
			array($account_id, $from_date . ' 00:00:00')
		)->result_array();

		$debit = 0;
		$credit = 0;
		foreach ($before as $tran) {
			if ($tran['debit_credit'] === 'C') $credit += (float)$tran['amount'];
			else $debit += (float)$tran['amount'];
		}
		$opening = $debit - $credit;

		$rows = $this->db->query(
			"SELECT * FROM transactions_history
			 WHERE transaction_account_id = ?
			   AND created_at >= ? AND created_at <= ?
			 ORDER BY created_at ASC, id ASC",
			array($account_id, $from_date . ' 00:00:00', $to_date . ' 23:59:59')
		)->result_array();

		$balance = $opening;
		$out = array();
		foreach ($rows as $tran) {
			$amt = (float)$tran['amount'];
			if ($tran['debit_credit'] === 'D') $balance += $amt;
			else $balance -= $amt;
			$tran['running_balance'] = $balance;
			$tran['debit'] = $tran['debit_credit'] === 'D' ? $amt : 0;
			$tran['credit'] = $tran['debit_credit'] === 'C' ? $amt : 0;
			$tran['detail'] = $this->_cash_transaction_detail($tran);
			$out[] = $tran;
		}

		$this->_json(array(
			'success' => true,
			'account' => $account,
			'from_date' => $from_date,
			'to_date' => $to_date,
			'opening_balance' => $opening,
			'closing_balance' => $balance,
			'rows' => $out,
		));
	}

	public function chart_of_accounts()
	{
		$this->_assert_section('chart_of_accounts');
		list($from, $to) = $this->_fy_range($this->input->get('from_date'), $this->input->get('to_date'));
		$rows = array();
		$expenseTree = array();
		$totals = array('opening' => 0, 'credit' => 0, 'debit' => 0, 'balance' => 0);

		$accounts = $this->db->query(
			'SELECT * FROM accounts ORDER BY type ASC, account_title ASC'
		)->result_array();
		foreach ($accounts as $account) {
			$isBank = ((int)$account['type'] === 1);
			$activity = $isBank
				? $this->_bank_statement_activity($account['id'], $from, $to)
				: $this->_account_activity($account['id'], $from, $to);
			$group = $isBank ? 'Main Accounts - Bank' : 'Main Accounts - Cash';
			$title = trim($account['account_title'] . ' ' . $account['account_name']);
			if ($isBank) {
				$balance = $this->_bank_statement_balance_as_of($account['id'], $to);
				$opening = $balance - $activity['credit'] + $activity['debit'];
				if ($opening < 0) {
					$activity['debit'] += abs($opening);
					$opening = 0;
				}
			} else {
				$opening = $this->_account_opening_balance($account['id'], $from);
				$balance = $opening + $activity['credit'] - $activity['debit'];
			}
			$row = $this->_money_row($title, $activity['credit'], $activity['debit'], $balance, 'Asset', $group, '', $opening);
			$row['account_id'] = (int)$account['id'];
			$rows[] = $row;
			$totals['opening'] += $row['opening'];
			$totals['credit'] += $row['credit'];
			$totals['debit'] += $row['debit'];
			$totals['balance'] += $row['balance'];
		}

		if ($this->_table_exists('petty_cash_college_wise')) {
			$pettyCash = $this->db->query(
				"SELECT petty_cash_college_wise.*, campuses.campus_name, users.first_name, users.last_name
				 FROM petty_cash_college_wise
				 LEFT JOIN campuses ON campuses.campus_id = petty_cash_college_wise.campus_id
				 LEFT JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 WHERE petty_cash_college_wise.petty_status = 1
				 ORDER BY campuses.campus_name ASC"
			)->result_array();
			foreach ($pettyCash as $petty) {
				$openingDate = date('Y-m-d', strtotime($from . ' -1 day'));
				$opening = $this->_petty_cash_balance_as_of($petty, $openingDate);
				$activity = $this->_petty_cash_activity($petty, $from, $to);
				$balance = $opening + $activity['credit'] - $activity['debit'];
				$title = trim(
					(isset($petty['campus_name']) ? $petty['campus_name'] : '') . ' - ' .
					(isset($petty['first_name']) ? $petty['first_name'] : '') . ' ' .
					(isset($petty['last_name']) ? $petty['last_name'] : '')
				);
				$row = $this->_money_row($title, $activity['credit'], $activity['debit'], $balance, 'Asset', 'Petty Cash Accounts', '', $opening);
				$row['petty_id'] = (int)$petty['id'];
				$rows[] = $row;
				$totals['opening'] += $row['opening'];
				$totals['credit'] += $row['credit'];
				$totals['debit'] += $row['debit'];
				$totals['balance'] += $row['balance'];
			}
		}

		if ($this->_table_exists('payments')) {
			$feeIncome = $this->db->query(
				"SELECT SUM(CASE WHEN actual_amount > 0 THEN actual_amount ELSE amount END) as total
				 FROM payments
				 WHERE paid = 1 AND actual_paid_date >= ? AND actual_paid_date <= ?",
				array($from, $to)
			)->row_array();
			$total = (float)(isset($feeIncome['total']) ? $feeIncome['total'] : 0);
			$row = $this->_money_row('Student Fee / Recovery Received', $total, 0, $total, 'Income', 'Credit / Income');
			$rows[] = $row;
			$totals['credit'] += $row['credit'];
			$totals['balance'] += $row['balance'];
		}

		if ($this->_table_exists('misc_incomes') && $this->_table_exists('transactions_history')) {
			$miscIncome = $this->db->query(
				"SELECT SUM(misc_incomes.amount) as amount
				 FROM misc_incomes
				 INNER JOIN transactions_history ON transactions_history.misc_id = misc_incomes.id
				 WHERE transactions_history.created_at >= ? AND transactions_history.created_at <= ?",
				array($from . ' 00:00:00', $to . ' 23:59:59')
			)->row_array();
			$amt = (float)(isset($miscIncome['amount']) ? $miscIncome['amount'] : 0);
			$row = $this->_money_row('Miscellaneous Income', $amt, 0, $amt, 'Income', 'Credit / Income');
			$rows[] = $row;
			$totals['credit'] += $row['credit'];
			$totals['balance'] += $row['balance'];
		}

		if ($this->_table_exists('expense_category') && $this->_table_exists('expenses')) {
			$expenseTree = $this->_expense_category_tree($from, $to);
			foreach ($expenseTree as $node) {
				$amount = (float)$node['total_amount'];
				$row = $this->_money_row($node['name'], 0, $amount, $amount, 'Expense', 'Debit / Expense Heads');
				$row['expense_category_id'] = (int)$node['expense_category_id'];
				$row['own_amount'] = (float)$node['own_amount'];
				$row['has_children'] = !empty($node['has_children']);
				$row['is_expense_tree'] = true;
				$rows[] = $row;
				$totals['debit'] += $row['debit'];
				$totals['balance'] += $row['balance'];
			}

			$pendingExpense = $this->db->query(
				"SELECT SUM(amount) as amount FROM expenses
				 WHERE date >= ? AND date <= ? AND approved_status = 0",
				array($from, $to)
			)->row_array();
			$pendingAmt = (float)(isset($pendingExpense['amount']) ? $pendingExpense['amount'] : 0);
			if ($pendingAmt > 0) {
				$row = $this->_money_row('Pending / Unapproved Expenses', 0, 0, $pendingAmt, 'Liability', 'Liabilities / Payables', '', $pendingAmt);
				$rows[] = $row;
				$totals['opening'] += $row['opening'];
				$totals['balance'] += $row['balance'];
			}
		} else {
			$expenseTree = array();
		}

		if ($this->_table_exists('loans') && $this->_table_exists('loan_plan')) {
			$loanRow = $this->db->query(
				"SELECT SUM(loan_plan.amount - IFNULL(loan_plan.amount_paid, 0)) as remaining
				 FROM loan_plan
				 INNER JOIN loans ON loans.id = loan_plan.loan_id
				 WHERE loans.status = 1"
			)->row_array();
			$remaining = (float)(isset($loanRow['remaining']) ? $loanRow['remaining'] : 0);
			if ($remaining > 0) {
				$row = $this->_money_row('Staff Loans / Advances Receivable', 0, 0, $remaining, 'Asset', 'Loans / Advances', '', $remaining);
				$rows[] = $row;
				$totals['opening'] += $row['opening'];
				$totals['balance'] += $row['balance'];
			}
		}

		$this->_json(array(
			'success' => true,
			'from_date' => $from,
			'to_date' => $to,
			'rows' => $rows,
			'expense_tree' => $expenseTree,
			'totals' => $totals,
		));
	}

	public function petty_cash()
	{
		$this->_assert_section('campus_petty_cash');
		$status = $this->input->get('status');
		if ($status === null || $status === '') $status = '1';
		$status = (int)$status;

		$rows = $this->db->query(
			"SELECT petty_cash_college_wise.*, campuses.campus_name,
					users.first_name, users.last_name, designations.designation_name
			 FROM petty_cash_college_wise
			 LEFT JOIN campuses ON campuses.campus_id = petty_cash_college_wise.campus_id
			 LEFT JOIN users ON users.user_id = petty_cash_college_wise.assign_to
			 LEFT JOIN designations ON designations.designation_id = users.designation_id
			 WHERE petty_cash_college_wise.petty_status = ?
			 ORDER BY campuses.campus_name ASC, petty_cash_college_wise.id DESC",
			array($status)
		)->result_array();

		$rows = $this->_filter_by_ids($rows, 'id', 'petty_cash_users');

		$out = array();
		foreach ($rows as $row) {
			$live = $this->_petty_live_balance($row['id']);
			$row['live_balance'] = $live;
			$row['remaining_amount_db'] = (float)$row['remaining_amount'];
			$row['remaining_amount'] = $live;
			$row['require_amount'] = (float)$row['amount'] - $live;
			$row['assign_to_name'] = trim(
				(isset($row['first_name']) ? $row['first_name'] : '') . ' ' .
				(isset($row['last_name']) ? $row['last_name'] : '')
			);
			$campus = isset($row['campus_name']) ? trim($row['campus_name']) : '';
			$bits = array();
			if ($row['assign_to_name'] !== '') $bits[] = $row['assign_to_name'];
			if ($campus !== '') $bits[] = $campus;
			$row['label'] = count($bits) ? implode(' · ', $bits) : ('Petty #' . $row['id']);
			$row['recovery_from_label'] = ((string)$row['recovery_from'] === '1') ? 'Cash in Hand' : 'Campus Recovery';
			$out[] = $row;
		}

		$activeCount = 0;
		$inactiveCount = 0;
		$counts = $this->db->query(
			'SELECT petty_status, COUNT(*) as cnt FROM petty_cash_college_wise GROUP BY petty_status'
		)->result_array();
		$allowed = $this->_access_id_list('petty_cash_users');
		if ($allowed === null) {
			foreach ($counts as $c) {
				if ((int)$c['petty_status'] === 1) $activeCount = (int)$c['cnt'];
				if ((int)$c['petty_status'] === 0) $inactiveCount = (int)$c['cnt'];
			}
		} else {
			if (count($allowed)) {
				$in = implode(',', array_map('intval', $allowed));
				$cRows = $this->db->query(
					"SELECT petty_status, COUNT(*) as cnt FROM petty_cash_college_wise
					 WHERE id IN ($in) GROUP BY petty_status"
				)->result_array();
				foreach ($cRows as $c) {
					if ((int)$c['petty_status'] === 1) $activeCount = (int)$c['cnt'];
					if ((int)$c['petty_status'] === 0) $inactiveCount = (int)$c['cnt'];
				}
			}
		}

		$this->_json(array(
			'success' => true,
			'status' => $status,
			'petty_cash' => $out,
			'active_count' => $activeCount,
			'inactive_count' => $inactiveCount,
			'can_add' => $this->_feature('add_pettycash'),
			'can_transfer' => $this->_feature('pettycash_funds_trasfer'),
			'can_change_rule' => $this->_feature('change_pettycash'),
		));
	}

	public function petty_cash_add()
	{
		$this->_assert_section('campus_petty_cash');
		if (!$this->_feature('add_pettycash') && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'No permission to add petty cash'), 403);
		}
		$b = $this->_body();
		$campus_id = isset($b['campus_id']) ? (int)$b['campus_id'] : 0;
		$recovery_from = isset($b['recovery_from']) ? $b['recovery_from'] : '';
		$user_id = isset($b['user_id']) ? (int)$b['user_id'] : 0;
		$amount = isset($b['amount']) ? (float)$b['amount'] : 0;
		$opening_balance = isset($b['opening_balance']) ? (float)$b['opening_balance'] : 0;

		if ($campus_id <= 0 || $user_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'campus_id and user_id required'), 422);
		}

		if ($this->_user_has_active_petty_cash($user_id)) {
			$this->_json(array(
				'success' => false,
				'message' => 'This user already has an active petty cash account.',
			), 422);
		}

		$now = date('Y-m-d H:i:s');
		$given = date('Y-m-d') . ' 00:00:00';
		$this->db->query(
			"INSERT INTO petty_cash_college_wise
			 (campus_id, recovery_from, assign_to, amount, remaining_amount, opening_balance, petty_status, created_by, created_at, given_date)
			 VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?)",
			array(
				$campus_id,
				$recovery_from,
				$user_id,
				$amount,
				$opening_balance,
				$opening_balance,
				(int)$this->current_user['user_id'],
				$now,
				$given,
			)
		);

		$this->_json(array(
			'success' => true,
			'id' => (int)$this->db->insert_id(),
			'message' => 'Petty cash added',
		));
	}

	public function petty_cash_update_rule()
	{
		$this->_assert_section('campus_petty_cash');
		if (!$this->_feature('change_pettycash') && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'No permission to change petty cash rule'), 403);
		}
		$b = $this->_body();
		$amount = isset($b['amount']) ? (float)$b['amount'] : 0;
		$user_id = 0;
		if (isset($b['assign_to'])) $user_id = (int)$b['assign_to'];
		elseif (isset($b['user_id'])) $user_id = (int)$b['user_id'];
		$id = isset($b['id']) ? (int)$b['id'] : 0;

		if ($id > 0) {
			$this->db->query(
				'UPDATE petty_cash_college_wise SET amount = ? WHERE id = ?',
				array($amount, $id)
			);
		} elseif ($user_id > 0) {
			$this->db->query(
				'UPDATE petty_cash_college_wise SET amount = ? WHERE assign_to = ?',
				array($amount, $user_id)
			);
		} else {
			$this->_json(array('success' => false, 'message' => 'assign_to/user_id or id required'), 422);
		}

		$this->_json(array('success' => true, 'message' => 'Petty cash rule updated'));
	}

	public function petty_cash_set_status()
	{
		$this->_assert_section('campus_petty_cash');
		if (!$this->_feature('change_pettycash') && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'No permission to change petty status'), 403);
		}
		$b = $this->_body();
		$id = isset($b['id']) ? (int)$b['id'] : 0;
		$petty_status = isset($b['petty_status']) ? (int)$b['petty_status'] : -1;
		if ($id <= 0 || ($petty_status !== 0 && $petty_status !== 1)) {
			$this->_json(array('success' => false, 'message' => 'id and petty_status (0|1) required'), 422);
		}

		$petty = $this->db->query(
			'SELECT * FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array($id)
		)->row_array();
		if (!$petty) {
			$this->_json(array('success' => false, 'message' => 'Petty cash not found'), 404);
		}

		if ($petty_status === 0) {
			$live = $this->_petty_live_balance($id);
			if ($live >= 1) {
				$this->_json(array(
					'success' => false,
					'message' => 'Cannot deactivate: remaining balance must be less than 1',
					'remaining_amount' => $live,
				), 422);
			}
		}

		if ($petty_status === 1 && $this->_user_has_active_petty_cash($petty['assign_to'], $id)) {
			$this->_json(array(
				'success' => false,
				'message' => 'This user already has an active petty cash account. Deactivate the existing one first.',
			), 422);
		}

		$this->db->query(
			'UPDATE petty_cash_college_wise SET petty_status = ? WHERE id = ?',
			array($petty_status, $id)
		);

		$this->_json(array('success' => true, 'message' => 'Status updated'));
	}

	public function petty_cash_transfer()
	{
		$this->_assert_section('campus_petty_cash');
		if (!$this->_feature('pettycash_funds_trasfer') && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'No permission to transfer petty cash'), 403);
		}
		$b = $this->_body();
		$from_petty_id = isset($b['from_petty_id']) ? (int)$b['from_petty_id'] : (isset($b['from_account_funds']) ? (int)$b['from_account_funds'] : 0);
		$to_account_id = isset($b['to_account_id']) ? (int)$b['to_account_id'] : (isset($b['account_id']) ? (int)$b['account_id'] : 0);
		$to_petty_id = isset($b['to_petty_id']) ? (int)$b['to_petty_id'] : (isset($b['petty_account_id']) ? (int)$b['petty_account_id'] : 0);
		$amount = isset($b['amount']) ? (float)$b['amount'] : (isset($b['amount_transfer']) ? (float)$b['amount_transfer'] : 0);
		$reason = isset($b['reason']) ? trim($b['reason']) : (isset($b['trasfer_reason']) ? trim($b['trasfer_reason']) : '');

		if ($from_petty_id <= 0 || $amount <= 0) {
			$this->_json(array('success' => false, 'message' => 'from_petty_id and amount required'), 422);
		}
		if ($to_account_id <= 0 && $to_petty_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'to_account_id or to_petty_id required'), 422);
		}

		$fromPetty = $this->db->query(
			'SELECT * FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array($from_petty_id)
		)->row_array();
		if (!$fromPetty) {
			$this->_json(array('success' => false, 'message' => 'From petty cash not found'), 404);
		}
		$available = $this->_petty_live_balance($from_petty_id);
		if ($available < 0) $available = 0;
		if ($amount > $available + 0.00001) {
			$this->_json(array(
				'success' => false,
				'message' => 'Amount exceeds available petty balance (' . number_format($available, 2) . ')',
				'available' => $available,
			), 422);
		}

		$image = '';
		if (!empty($b['proof_image'])) {
			$image = basename((string)$b['proof_image']);
		} elseif (!empty($b['proof'])) {
			$image = basename((string)$b['proof']);
		} else {
			$image = $this->_upload_proof();
		}

		$actor = $this->_actor_name();
		$now = date('Y-m-d H:i:s');

		// Match Pettycash::funds_transfer — empty to_petty means transfer to cash account
		if ($to_petty_id <= 0) {
			$this->db->query(
				'UPDATE petty_cash_college_wise SET remaining_amount = remaining_amount - ? WHERE id = ?',
				array($amount, $from_petty_id)
			);
			$this->db->query(
				'UPDATE accounts SET amount = amount + ? WHERE id = ?',
				array($amount, $to_account_id)
			);
			$this->db->query(
				"INSERT INTO transactions_history
				 (from_pettycash_id, to_account_id, transaction_account_id, amount, debit_credit, transaction_by, reason, proof_image, created_at)
				 VALUES (?, ?, ?, ?, 'D', ?, ?, ?, ?)",
				array($from_petty_id, $to_account_id, $to_account_id, $amount, $actor, $reason, $image, $now)
			);
			$this->db->query(
				"INSERT INTO petty_cash_history
				 (debit_credit, amount_given, from_pettycash_id, to_account, transaction_pettycash_account, status, reason, proof_image, transaction_by, created_at)
				 VALUES ('C', ?, ?, ?, ?, '1', ?, ?, ?, ?)",
				array($amount, $from_petty_id, $to_account_id, $from_petty_id, $reason, $image, $actor, $now)
			);
		} else {
			$this->db->query(
				'UPDATE petty_cash_college_wise SET remaining_amount = remaining_amount + ? WHERE id = ?',
				array($amount, $to_petty_id)
			);
			$this->db->query(
				'UPDATE petty_cash_college_wise SET remaining_amount = remaining_amount - ? WHERE id = ?',
				array($amount, $from_petty_id)
			);
			$this->db->query(
				"INSERT INTO petty_cash_history
				 (debit_credit, amount_given, from_pettycash_id, to_pettycash_id, transaction_pettycash_account, status, reason, proof_image, transaction_by, created_at)
				 VALUES ('D', ?, ?, ?, ?, '1', ?, ?, ?, ?)",
				array($amount, $from_petty_id, $to_petty_id, $to_petty_id, $reason, $image, $actor, $now)
			);
			$this->db->query(
				"INSERT INTO petty_cash_history
				 (debit_credit, amount_given, from_pettycash_id, to_pettycash_id, transaction_pettycash_account, status, reason, proof_image, transaction_by, created_at)
				 VALUES ('C', ?, ?, ?, ?, '1', ?, ?, ?, ?)",
				array($amount, $from_petty_id, $to_petty_id, $from_petty_id, $reason, $image, $actor, $now)
			);
		}

		$this->_json(array('success' => true, 'message' => 'Petty cash transferred', 'proof_image' => $image));
	}

	public function petty_cash_statement()
	{
		$id = (int)$this->input->get('id');
		$from_date = $this->input->get('from_date');
		$to_date = $this->input->get('to_date');
		if ($id <= 0) {
			$this->_json(array('success' => false, 'message' => 'id required'), 422);
		}
		if (!$from_date) $from_date = date('Y-m-01');
		if (!$to_date) $to_date = date('Y-m-d');

		$check = $this->db->query(
			'SELECT * FROM petty_cash_college_wise WHERE id = ? LIMIT 1',
			array($id)
		)->row_array();
		if (!$check) {
			$this->_json(array('success' => false, 'message' => 'Petty cash not found'), 404);
		}

		if (!$this->_can_view_petty_cash_statement($id, (int)$check['assign_to'])) {
			$this->_json(array('success' => false, 'message' => 'No access to this petty cash'), 403);
		}

		$assignTo = (int)$check['assign_to'];
		$openbalance = (float)$check['opening_balance'];
		$givenDate = !empty($check['given_date']) ? $check['given_date'] : '1970-01-01';

		$expenseamount = $this->db->query(
			"SELECT SUM(amount) as amount FROM expenses
			 WHERE add_by_id = ?
			   AND actual_date >= ?
			   AND actual_date < ?
			   AND paid_type = 'cash'
			   AND expense_id NOT IN (SELECT expense_id FROM bank_reconciliation_statement WHERE expense_id IS NOT NULL)",
			array($assignTo, $givenDate, $from_date)
		)->row_array();

		$expensereverseamount = $this->db->query(
			"SELECT SUM(cash_reversal.amount) as amount
			 FROM cash_reversal
			 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
			 WHERE expenses.add_by_id = ?
			   AND cash_reversal.created_at < ?",
			array($assignTo, $from_date . ' 00:00:00')
		)->row_array();

		$trans_before = $this->db->query(
			"SELECT id as trans_id, amount_given as amount, debit_credit, created_at
			 FROM petty_cash_history
			 WHERE transaction_pettycash_account = ? AND created_at < ?",
			array($id, $from_date)
		)->result_array();

		$debit = 0;
		$credit = 0;
		foreach ($trans_before as $tran) {
			if ($tran['debit_credit'] === 'C') $credit += (float)$tran['amount'];
			else $debit += (float)$tran['amount'];
		}

		$revBefore = (float)(isset($expensereverseamount['amount']) ? $expensereverseamount['amount'] : 0);
		$expBefore = (float)(isset($expenseamount['amount']) ? $expenseamount['amount'] : 0);
		$openbalance = ($openbalance + $debit + $revBefore) - $credit - $expBefore;

		$expenses = $this->db->query(
			"SELECT expenses.expense_id as trans_id, expenses.user_id as user_id,
					CONCAT(IFNULL(expense_category.name,''),' - ',IFNULL(expenses.title,''),' - ',IFNULL(expenses.purpose,''),' - ',IFNULL(campuses.campus_name,''),' - ',IFNULL(expenses.date,'')) as detail,
					'exp' as trans_type, expenses.amount as amount, 'C' as debit_credit,
					expenses.approved_status as expstatus, expenses.actual_date as created_at,
					'' as reason, expenses.image, expenses.add_by as trans_by
			 FROM expenses
			 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
			 LEFT JOIN users ON users.user_id = expenses.add_by_id
			 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
			 WHERE expenses.add_by_id = ?
			   AND expenses.actual_date >= ? AND expenses.actual_date <= ?
			   AND paid_type = 'cash'
			   AND expense_id NOT IN (SELECT expense_id FROM bank_reconciliation_statement WHERE expense_id IS NOT NULL)",
			array($assignTo, $from_date . ' 00:00:00', $to_date . ' 23:59:59')
		)->result_array();

		$reversals = $this->db->query(
			"SELECT cash_reversal.id as trans_id, expenses.user_id as user_id,
					CONCAT('Reversal against ',IFNULL(expense_category.name,''),' - ',IFNULL(expenses.title,''),' - ',IFNULL(expenses.purpose,''),' - ',IFNULL(campuses.campus_name,''),' - ',IFNULL(expenses.date,'')) as detail,
					'exp' as trans_type, cash_reversal.amount as amount, 'D' as debit_credit,
					'Reversal' as expstatus, cash_reversal.created_at as created_at,
					'Reversal against Expense' as reason, expenses.image, expenses.add_by as trans_by
			 FROM cash_reversal
			 LEFT JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
			 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
			 LEFT JOIN users ON users.user_id = expenses.add_by_id
			 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
			 WHERE expenses.add_by_id = ?
			   AND cash_reversal.created_at >= ? AND cash_reversal.created_at <= ?",
			array($assignTo, date('Y-m-d', strtotime($from_date)) . ' 00:00:00', date('Y-m-d', strtotime($to_date)) . ' 23:59:59')
		)->result_array();

		$trans = $this->db->query(
			"SELECT id as trans_id, 'receive from' as detail, '0' as user_id, 'trans' as trans_type,
					amount_given as amount, '' as expstatus, debit_credit, created_at,
					proof_image as image, reason, transaction_by as trans_by,
					to_pettycash_id, to_account, from_pettycash_id, from_account
			 FROM petty_cash_history
			 WHERE transaction_pettycash_account = ?
			   AND created_at >= ? AND created_at <= ?",
			array($id, $from_date . ' 00:00:00', $to_date . ' 23:59:59')
		)->result_array();

		$merged = array_merge($expenses, $trans, $reversals);
		foreach ($merged as $key => $petty) {
			if (isset($petty['trans_type']) && $petty['trans_type'] === 'trans') {
				$merged[$key]['detail'] = $this->_petty_history_detail($petty);
			} elseif (!empty($petty['user_id']) && (string)$petty['user_id'] !== '0') {
				$userdata = $this->db->query(
					'SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1',
					array((int)$petty['user_id'])
				)->row_array();
				if ($userdata) {
					$merged[$key]['detail'] = $petty['detail'] . ' ' . $userdata['first_name'] . ' ' . $userdata['last_name'];
				}
			}
		}

		usort($merged, function ($a, $b) {
			$ta = strtotime($a['created_at']);
			$tb = strtotime($b['created_at']);
			if ($ta == $tb) return 0;
			return ($ta < $tb) ? -1 : 1;
		});

		$balance = $openbalance;
		$out = array();
		foreach ($merged as $row) {
			$amt = (float)$row['amount'];
			if ($row['debit_credit'] === 'D') $balance += $amt;
			else $balance -= $amt;
			$row['debit'] = $row['debit_credit'] === 'D' ? $amt : 0;
			$row['credit'] = $row['debit_credit'] === 'C' ? $amt : 0;
			$row['running_balance'] = $balance;
			$out[] = $row;
		}

		$this->_json(array(
			'success' => true,
			'petty' => $check,
			'from_date' => $from_date,
			'to_date' => $to_date,
			'opening_balance' => $openbalance,
			'closing_balance' => $balance,
			'rows' => $out,
		));
	}

	public function campuses()
	{
		$rows = $this->db->query(
			'SELECT campus_id, campus_name FROM campuses WHERE status = 1 ORDER BY campus_name ASC'
		)->result_array();
		$this->_json(array('success' => true, 'campuses' => $rows));
	}

	public function users()
	{
		$campus_id = (int)$this->input->get('campus_id');
		$sql = "SELECT user_id, first_name, last_name, campus_id, designation_id, department_id, status
				FROM users
				WHERE status = '1'";
		$params = array();
		if ($campus_id > 0) {
			$sql .= ' AND campus_id = ?';
			$params[] = $campus_id;
		}
		$sql .= ' ORDER BY first_name ASC, last_name ASC';
		$rows = $this->db->query($sql, $params)->result_array();
		foreach ($rows as &$r) {
			$r['name'] = trim($r['first_name'] . ' ' . $r['last_name']);
		}
		$this->_json(array('success' => true, 'users' => $rows));
	}

	/* ========================================================================
	 * Phase 0 dayops notes (documented, not a separate endpoint):
	 * - Daily closings: Closing::index / closenow / viewclosing / verify_closing_now
	 * - Closing persons: Closing::closing_person / add_closing_person
	 * - Day closing report: Reports::PettyCashReport (petty + campus closing snapshot)
	 * Phase 2 below ports those essentials for the Accounts SPA.
	 * ======================================================================== */

	private function _field_exists($table, $field)
	{
		return $this->_table_exists($table) && $this->db->field_exists($field, $table);
	}

	private function _closing_for_date($campus_id, $date, $lock = false)
	{
		$sql = "SELECT * FROM closing_perday
				WHERE campus_id = ?
				  AND for_day = ? AND for_month = ? AND for_year = ?";
		if ($lock) $sql .= ' FOR UPDATE';
		return $this->db->query($sql, array(
			(int)$campus_id,
			date('d', strtotime($date)),
			date('m', strtotime($date)),
			date('Y', strtotime($date)),
		))->row_array();
	}

	private function _pos_sales_active_sql()
	{
		if ($this->_field_exists('products', 'return_status')) {
			return ' AND (return_status = 0 OR return_status IS NULL)';
		}
		return '';
	}

	private function _pos_sales_sum($campus_id, $sold_date, $only_unclosed = true)
	{
		if (!$this->_table_exists('products') || !$this->_field_exists('products', 'sold_amount')) {
			return 0.0;
		}
		$sql = "SELECT COALESCE(SUM(sold_amount),0) AS total FROM products
				WHERE sold = 1 AND campus_id = ? AND sold_date = ?";
		$sql .= $this->_pos_sales_active_sql();
		$params = array((int)$campus_id, $sold_date);
		if ($only_unclosed && $this->_field_exists('products', 'closing_id')) {
			$sql .= " AND (closing_id IS NULL OR closing_id = '' OR closing_id = '0')";
		}
		$row = $this->db->query($sql, $params)->row_array();
		return (float)(isset($row['total']) ? $row['total'] : 0);
	}

	private function _pos_sales_rows($campus_id, $sold_date, $only_unclosed = true)
	{
		if (!$this->_table_exists('products')) return array();
		$sql = "SELECT products.*";
		if ($this->_table_exists('product_names')) {
			$sql .= ", product_names.product_name";
		}
		if ($this->_table_exists('users')) {
			$sql .= ", CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS sold_by_name";
		}
		$sql .= " FROM products";
		if ($this->_table_exists('product_names')) {
			$sql .= " LEFT JOIN product_names ON product_names.product_name_id = products.product_name_id";
		}
		if ($this->_table_exists('users') && $this->_field_exists('products', 'sold_by')) {
			$sql .= " LEFT JOIN users ON users.user_id = products.sold_by";
		}
		$sql .= " WHERE products.sold = 1 AND products.campus_id = ? AND products.sold_date = ?";
		$sql .= str_replace('return_status', 'products.return_status', $this->_pos_sales_active_sql());
		$params = array((int)$campus_id, $sold_date);
		if ($only_unclosed && $this->_field_exists('products', 'closing_id')) {
			$sql .= " AND (products.closing_id IS NULL OR products.closing_id = '' OR products.closing_id = '0')";
		}
		$sql .= " ORDER BY products.invoice_no DESC";
		return $this->db->query($sql, $params)->result_array();
	}

	private function _pos_sales_by_closing($campus_id, $campus_closing_id)
	{
		if (!$this->_table_exists('products') || !$this->_field_exists('products', 'closing_id')) {
			return array();
		}
		$sql = "SELECT products.*";
		if ($this->_table_exists('product_names')) {
			$sql .= ", product_names.product_name";
		}
		if ($this->_table_exists('users')) {
			$sql .= ", CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS sold_by_name";
		}
		$sql .= " FROM products";
		if ($this->_table_exists('product_names')) {
			$sql .= " LEFT JOIN product_names ON product_names.product_name_id = products.product_name_id";
		}
		if ($this->_table_exists('users') && $this->_field_exists('products', 'sold_by')) {
			$sql .= " LEFT JOIN users ON users.user_id = products.sold_by";
		}
		$sql .= " WHERE products.sold = 1 AND products.campus_id = ? AND products.closing_id = ?";
		$sql .= str_replace('return_status', 'products.return_status', $this->_pos_sales_active_sql());
		$sql .= " ORDER BY products.invoice_no DESC";
		return $this->db->query($sql, array((int)$campus_id, $campus_closing_id))->result_array();
	}

	/** Legacy Closing::viewclosing fee rows (student/course/cnic). */
	private function _closing_detail_fees_by_ccid($campus_closing_id)
	{
		return $this->db->query(
			"SELECT payments.*, students.first_name, students.last_name, students.roll_no, students.cnic,
					courses.course_name
			 FROM payments
			 LEFT JOIN students ON students.student_id = payments.student_id
			 LEFT JOIN courses ON courses.course_id = students.course_id
			 WHERE payments.closing_id = ?",
			array($campus_closing_id)
		)->result_array();
	}

	private function _closing_detail_assets_by_ccid($campus_id, $campus_closing_id)
	{
		if (!$this->_table_exists('asset_sales')) return array();
		$sql = "SELECT asset_sales.*, asset_sales.created_at AS sale_date";
		if ($this->_table_exists('product_names')) {
			$sql .= ", product_names.product_name";
		}
		$sql .= " FROM asset_sales";
		if ($this->_table_exists('products')) {
			$sql .= " INNER JOIN products ON products.sale_id = asset_sales.id";
			if ($this->_table_exists('product_names')) {
				$sql .= " LEFT JOIN product_names ON product_names.product_name_id = products.product_name_id";
			}
			$sql .= " WHERE asset_sales.closing_id = ? AND products.campus_id = ?";
			return $this->db->query($sql, array($campus_closing_id, (int)$campus_id))->result_array();
		}
		$sql .= " WHERE asset_sales.closing_id = ?";
		return $this->db->query($sql, array($campus_closing_id))->result_array();
	}

	private function _closing_detail_sales_by_ccid($campus_id, $campus_closing_id)
	{
		if (!$this->_table_exists('sales') || !$this->_field_exists('sales', 'closing_id')) return array();
		$sql = "SELECT sales.*, sales_payments.payment_amount, people.first_name, people.last_name, people.phone_number
				FROM sales
				LEFT JOIN sales_payments ON sales_payments.sale_id = sales.sale_id
				LEFT JOIN people ON people.person_id = sales.customer_id
				WHERE sales.closing_id = ? AND sales.campus_id = ?";
		return $this->db->query($sql, array($campus_closing_id, (int)$campus_id))->result_array();
	}

	private function _closing_detail_loans_by_ccid($campus_closing_id)
	{
		if (!$this->_table_exists('loan_plan')) return array();
		if ($this->_table_exists('loans') && $this->_table_exists('users')) {
			return $this->db->query(
				"SELECT loan_plan.*, loan_plan.id AS id, loans.cash_given, loans.user_id AS loan_user_id,
						users.first_name, users.last_name, users.father_name, users.cnic, users.mobile, users.emergency_no
				 FROM loan_plan
				 INNER JOIN loans ON loans.id = loan_plan.loan_id
				 INNER JOIN users ON users.user_id = loans.user_id
				 WHERE loan_plan.closing_id = ?",
				array($campus_closing_id)
			)->result_array();
		}
		return $this->db->query(
			'SELECT loan_plan.* FROM loan_plan WHERE closing_id = ?',
			array($campus_closing_id)
		)->result_array();
	}

	private function _upload_url($filename)
	{
		if (!$filename) return null;
		if (preg_match('#^https?://#i', $filename)) return $filename;
		return base_url('uploads/' . ltrim($filename, '/'));
	}

	private function _closing_flags()
	{
		$is_admin = $this->_is_admin();
		$access = $this->_access();
		$can_cash = $is_admin || (!empty($access['dailyclosing']) && (string)$access['dailyclosing'] === '1');
		$can_bank = $is_admin || (!empty($access['dailybankclosing']) && (string)$access['dailybankclosing'] === '1');
		$can_conciliation_edit = $is_admin
			|| (!empty($access['closing_conciliation_edit']) && (string)$access['closing_conciliation_edit'] === '1');
		$can_closing_amount_edit = $is_admin
			|| (!empty($access['closing_amount_edit']) && (string)$access['closing_amount_edit'] === '1');
		return array(
			'is_admin' => $is_admin,
			'can_dailyclosing' => $can_cash,
			'can_dailybankclosing' => $can_bank,
			'can_conciliation_edit' => $can_conciliation_edit,
			'can_closing_amount_edit' => $can_closing_amount_edit,
		);
	}

	private function _account_display_fields($row)
	{
		list($bank, $accountno) = $this->_parse_account_name(isset($row['account_name']) ? $row['account_name'] : '');
		$title = isset($row['account_title']) ? trim($row['account_title']) : '';
		$bank = trim($bank);
		$accountno = trim($accountno);
		$parts = array();
		if ($title !== '') $parts[] = $title;
		if ($bank !== '') $parts[] = $bank;
		if ($accountno !== '') $parts[] = $accountno;
		$label = count($parts) ? implode(' · ', $parts) : (isset($row['account_name']) ? $row['account_name'] : ('Account #' . (isset($row['id']) ? $row['id'] : '')));
		$row['bank'] = $bank;
		$row['accountno'] = $accountno;
		$row['label'] = $label;
		return $row;
	}

	private function _bank_accounts_rows()
	{
		if (!$this->_table_exists('accounts')) return array();
		$rows = $this->db->query(
			"SELECT id, account_name, account_title, amount, type
			 FROM accounts WHERE type = '1' OR type = 1
			 ORDER BY account_title ASC, account_name ASC"
		)->result_array();
		$out = array();
		foreach ($rows as $row) $out[] = $this->_account_display_fields($row);
		return $out;
	}

	private function _brs_cash_accounts()
	{
		if (!$this->_table_exists('accounts')) return array();
		$rows = $this->db->query(
			"SELECT id, account_name, account_title, amount, type
			 FROM accounts WHERE type = '0' OR type = 0
			 ORDER BY account_title ASC, account_name ASC"
		)->result_array();
		$out = array();
		foreach ($rows as $row) $out[] = $this->_account_display_fields($row);
		return $out;
	}

	/** Same SQL as Closing::index / accountsclosing side panels */
	private function _campus_last_closings()
	{
		if (!$this->_table_exists('closing_perday')) return array();
		$sql = 'SELECT closing_perday.campus_id, campus_name,
				(SELECT for_day FROM closing_perday WHERE campus_id = campuses.campus_id
					ORDER BY closing_perday.for_year DESC, closing_perday.for_month DESC, closing_perday.for_day DESC LIMIT 1) AS day,
				(SELECT for_month FROM closing_perday WHERE campus_id = campuses.campus_id
					ORDER BY closing_perday.for_year DESC, closing_perday.for_month DESC, closing_perday.for_day DESC LIMIT 1) AS month,
				MAX(for_year) AS year
				FROM closing_perday
				LEFT JOIN campuses ON campuses.campus_id = closing_perday.campus_id
				WHERE (SELECT COUNT(*) FROM closing_persons
					WHERE closing_persons.campus_id = closing_perday.campus_id
					  AND closing_persons.active_status = 1) > 0
				GROUP BY closing_perday.campus_id';
		return $this->db->query($sql)->result_array();
	}

	private function _campus_last_verified()
	{
		if (!$this->_table_exists('closing_perday')) return array();
		$sql = 'SELECT closing_perday.campus_id, campus_name,
				(SELECT for_day FROM closing_perday WHERE campus_id = campuses.campus_id AND checked_by = "1"
					ORDER BY closing_perday.for_year DESC, closing_perday.for_month DESC, closing_perday.for_day DESC LIMIT 1) AS day,
				(SELECT for_month FROM closing_perday WHERE campus_id = campuses.campus_id AND checked_by = "1"
					ORDER BY closing_perday.for_year DESC, closing_perday.for_month DESC, closing_perday.for_day DESC LIMIT 1) AS month,
				(SELECT for_year FROM closing_perday WHERE campus_id = campuses.campus_id AND checked_by = "1"
					ORDER BY closing_perday.for_year DESC, closing_perday.for_month DESC, closing_perday.for_day DESC LIMIT 1) AS year
				FROM closing_perday
				LEFT JOIN campuses ON campuses.campus_id = closing_perday.campus_id
				WHERE (SELECT COUNT(*) FROM closing_persons
					WHERE closing_persons.campus_id = closing_perday.campus_id
					  AND closing_persons.active_status = 1) > 0
				GROUP BY closing_perday.campus_id';
		return $this->db->query($sql)->result_array();
	}

	private function _ymd_from_parts($row)
	{
		if (!$row || empty($row['year']) || empty($row['month']) || empty($row['day'])) return null;
		return sprintf('%04d-%02d-%02d', (int)$row['year'], (int)$row['month'], (int)$row['day']);
	}

	private function _date_picker_min($verified_rows)
	{
		if ($this->_is_admin()) return null;
		$min = null;
		foreach ($verified_rows as $row) {
			$d = $this->_ymd_from_parts($row);
			if (!$d) continue;
			if ($min === null || $d < $min) $min = $d;
		}
		return $min;
	}

	private function _is_checked($val)
	{
		return $val !== null && $val !== '' && (string)$val !== '0' && strtoupper((string)$val) !== 'NULL';
	}

	private function _closing_status_label($closed, $close_type, $transaction_no)
	{
		if (!$closed) return 'OPEN';
		if ((string)$close_type !== '2' && ($transaction_no === null || $transaction_no === '')) {
			return 'PARTIALLY_CLOSED';
		}
		return 'CLOSED';
	}

	private function _accounts_status_label($closed, $checked_by)
	{
		if (!$closed) return null;
		return $this->_is_checked($checked_by) ? 'Verified' : 'UnVerified';
	}

	private function _next_verify_date($campus_id, $verified_rows)
	{
		foreach ($verified_rows as $row) {
			if ((int)$row['campus_id'] === (int)$campus_id) {
				$d = $this->_ymd_from_parts($row);
				if (!$d) return null;
				return date('Y-m-d', strtotime($d . ' +1 day'));
			}
		}
		return null;
	}

	/** Legacy closingsheet: close only when selected_date === last_closing + 1 day */
	private function _next_close_date($campus_id, $last_closings)
	{
		foreach ($last_closings as $row) {
			if ((int)$row['campus_id'] === (int)$campus_id) {
				$d = $this->_ymd_from_parts($row);
				if (!$d) return null;
				return date('Y-m-d', strtotime($d . ' +1 day'));
			}
		}
		return null;
	}

	private function _assert_sequential_verify($campus_id, $closing_date, $verified_rows)
	{
		$next = $this->_next_verify_date((int)$campus_id, $verified_rows);
		if ($next !== null && $closing_date !== $next) {
			$this->_json(array(
				'success' => false,
				'message' => 'Verify sequentially: next day after last verification is ' . $next,
			), 400);
		}
	}

	private function _closing_ymd_from_row($row)
	{
		return sprintf(
			'%04d-%02d-%02d',
			(int)$row['for_year'],
			(int)$row['for_month'],
			(int)$row['for_day']
		);
	}

	private function _user_can_close_campus($campus_id)
	{
		$persons = $this->_closing_persons_rows(true);
		foreach ($persons as $p) {
			if ((int)$p['campus_id'] === (int)$campus_id) return true;
		}
		return false;
	}

	/** Collect unclosed fee/asset/loan/pos lines + totals for a campus/date (Closing::index / viewclosing). */
	private function _campus_closing_bundle($campus_id, $date)
	{
		$campus_id = (int)$campus_id;
		$yesterday = date('Y-m-d', strtotime($date . ' -1 day'));
		$yest_closed = $this->_closing_for_date($campus_id, $yesterday);
		$fee_ids = array();
		$sale_ids = array();
		$loan_ids = array();
		$fee_amount = 0.0;
		$asset_amount = 0.0;
		$sale_amount = 0.0;
		$loan_amount = 0.0;
		$pos_amount = 0.0;
		$fee_lines = array();
		$asset_lines = array();
		$loan_lines = array();
		$pos_lines = array();

		// Fee payments (college) — today + yesterday orphans if yesterday was closed
		$dates = array($date);
		if ($yest_closed) $dates[] = $yesterday;

		foreach ($dates as $d) {
			$only_unclosed = ($d === $yesterday);
			$feeSelect = "SELECT payments.*, students.first_name, students.last_name, students.roll_no
				 FROM payments
				 LEFT JOIN students ON students.student_id = payments.student_id
				 WHERE submitted_fee_campus_id = ?
				   AND merged_challan IS NOT NULL AND actual_amount > 0
				   AND fee_pay_through = 'college'
				   AND actual_paid_date = ?"
				 . ($only_unclosed ? " AND closing_id IS NULL" : "")
				 . " GROUP BY CASE WHEN merged_challan IS NOT NULL THEN merged_challan ELSE '' END";
			$merged = $this->db->query($feeSelect, array($campus_id, $d))->result_array();
			$single = $this->db->query(
				"SELECT payments.*, students.first_name, students.last_name, students.roll_no
				 FROM payments
				 LEFT JOIN students ON students.student_id = payments.student_id
				 WHERE submitted_fee_campus_id = ?
				   AND merged_challan IS NULL
				   AND fee_pay_through = 'college'
				   AND actual_paid_date = ?
				   AND paid = 1"
				 . ($only_unclosed ? " AND closing_id IS NULL" : ""),
				array($campus_id, $d)
			)->result_array();
			foreach (array_merge($merged, $single) as $p) {
				$fee_ids[] = (int)$p['id'];
				$fee_amount += (float)$p['actual_amount'];
				$fee_lines[] = $p;
			}
		}

		if ($this->_table_exists('asset_sales')) {
			foreach ($dates as $d) {
				$only_unclosed = ($d === $yesterday);
				$sql = "SELECT asset_sales.* FROM asset_sales
						INNER JOIN products ON products.product_id = asset_sales.product_id
						WHERE products.campus_id = ?
						  AND asset_sales.sold_date >= ? AND asset_sales.sold_date <= ?";
				$params = array($campus_id, $d . ' 00:00:00', $d . ' 23:59:59');
				if ($only_unclosed && $this->_field_exists('asset_sales', 'closing_id')) {
					$sql .= ' AND asset_sales.closing_id IS NULL';
				}
				$rows = $this->db->query($sql, $params)->result_array();
				foreach ($rows as $r) {
					$sale_ids[] = (int)$r['id'];
					$asset_amount += (float)$r['sale_amount'];
					$asset_lines[] = $r;
				}
			}
		}

		if ($this->_table_exists('sales') && $this->_table_exists('sales_payments')) {
			foreach ($dates as $d) {
				$row = $this->db->query(
					"SELECT COALESCE(SUM(sales_payments.payment_amount),0) AS total
					 FROM sales
					 LEFT JOIN sales_payments ON sales_payments.sale_id = sales.sale_id
					 WHERE sales.campus_id = ?
					   AND sales.sale_time >= ? AND sales.sale_time <= ?",
					array($campus_id, $d . ' 00:00:00', $d . ' 23:59:59')
				)->row_array();
				$sale_amount += (float)(isset($row['total']) ? $row['total'] : 0);
			}
		}

		if ($this->_table_exists('loan_plan')) {
			foreach ($dates as $d) {
				$only_unclosed = ($d === $yesterday);
				$sql = "SELECT loan_plan.*";
				if ($this->_table_exists('loans') && $this->_table_exists('users')) {
					$sql .= ", users.first_name, users.last_name, loan_plan.id AS id
							 FROM loan_plan
							 LEFT JOIN loans ON loans.id = loan_plan.loan_id
							 LEFT JOIN users ON users.user_id = loans.user_id
							 WHERE loan_plan.paid_date = ? AND loan_plan.campus_id = ? AND loan_plan.paid_at = 'cash'";
				} else {
					$sql .= " FROM loan_plan WHERE paid_date = ? AND campus_id = ? AND paid_at = 'cash'";
				}
				$params = array($d, $campus_id);
				if ($only_unclosed && $this->_field_exists('loan_plan', 'closing_id')) {
					$sql .= ' AND loan_plan.closing_id IS NULL';
				}
				$rows = $this->db->query($sql, $params)->result_array();
				foreach ($rows as $r) {
					$loan_ids[] = (int)$r['id'];
					$loan_amount += (float)$r['amount_paid'];
					$loan_lines[] = $r;
				}
			}
		}

		$pos_amount = $this->_pos_sales_sum($campus_id, $date, true);
		$pos_lines = $this->_pos_sales_rows($campus_id, $date, true);
		if ($yest_closed) {
			$pos_amount += $this->_pos_sales_sum($campus_id, $yesterday, true);
			$pos_lines = array_merge($pos_lines, $this->_pos_sales_rows($campus_id, $yesterday, true));
		}

		$total = $fee_amount + $sale_amount + $asset_amount + $loan_amount + $pos_amount;
		return array(
			'total' => $total,
			'fee_amount' => $fee_amount,
			'sale_amount' => $sale_amount,
			'asset_amount' => $asset_amount,
			'loan_amount' => $loan_amount,
			'pos_amount' => $pos_amount,
			'fee_ids' => array_values(array_unique($fee_ids)),
			'sale_ids' => array_values(array_unique($sale_ids)),
			'loan_ids' => array_values(array_unique($loan_ids)),
			'fee_lines' => $fee_lines,
			'asset_lines' => $asset_lines,
			'loan_lines' => $loan_lines,
			'pos_lines' => $pos_lines,
			'yest_closed' => (bool)$yest_closed,
		);
	}

	private function _next_campus_closing_id($campus_id)
	{
		$row = $this->db->query(
			"SELECT CONCAT(LEFT(`campus_closing_id`,3),
				MAX(CAST(SUBSTRING(`campus_closing_id`, 4, LENGTH(`campus_closing_id`)-2) AS UNSIGNED))+1
			) AS closing_id
			 FROM closing_perday WHERE campus_id = ?",
			array((int)$campus_id)
		)->row_array();
		if ($row && !empty($row['closing_id']) && $row['closing_id'] !== null) {
			return $row['closing_id'];
		}
		$prefix = str_pad((string)$campus_id, 3, '0', STR_PAD_LEFT);
		return $prefix . '1';
	}

	private function _closing_persons_rows($active_only = true)
	{
		if (!$this->_table_exists('closing_persons')) return array();
		$sql = "SELECT closing_persons.*, campuses.campus_name,
					users.first_name, users.last_name,
					CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS person_name,
					closing_persons.campus_id AS campus_id
				FROM closing_persons
				LEFT JOIN campuses ON campuses.campus_id = closing_persons.campus_id
				LEFT JOIN users ON users.user_id = closing_persons.user_id
				WHERE 1=1";
		$params = array();
		if ($active_only) {
			$sql .= ' AND closing_persons.active_status = 1';
		}
		if (!$this->_is_admin()) {
			$uid = (int)$this->current_user['user_id'];
			$access = $this->_access();
			if (!empty($access['view_campus_closings']) && (string)$access['view_campus_closings'] === '1'
				&& !empty($access['campus_closing_ids'])) {
				$ids = array_filter(array_map('trim', explode(',', $access['campus_closing_ids'])));
				if ($ids) {
					$sql .= ' AND closing_persons.id IN (' . implode(',', array_map('intval', $ids)) . ')';
				} else {
					$sql .= ' AND 1=0';
				}
			} else {
				$sql .= ' AND closing_persons.user_id = ?';
				$params[] = $uid;
			}
		}
		$sql .= ' ORDER BY campuses.campus_name ASC';
		return $this->db->query($sql, $params)->result_array();
	}

	/**
	 * Legacy: Closing::index
	 * GET closings?date=YYYY-MM-DD
	 */
	public function closings()
	{
		$this->_assert_section(array('dailyclosing','dailybankclosing','view_campus_closings'));
		$date = $this->input->get('date');
		if (!$date) $date = date('Y-m-d');
		$flags = $this->_closing_flags();
		$persons = $this->_closing_persons_rows(true);
		$campus_last_closings = $this->_campus_last_closings();
		$campus_last_verified = $this->_campus_last_verified();
		$bank_accounts = $this->_bank_accounts_rows();
		$out = array();

		foreach ($persons as $row) {
			$campus_id = (int)$row['campus_id'];
			$closed = $this->_closing_for_date($campus_id, $date);
			$person_name = trim(isset($row['person_name']) ? $row['person_name'] : '');
			$next_close = $this->_next_close_date($campus_id, $campus_last_closings);
			// Legacy: close buttons only when date is exactly last_closing+1 (or first close ever)
			$sequential_close_ok = ($next_close === null || $date === $next_close);
			$item = array(
				'person_id' => isset($row['id']) ? (int)$row['id'] : 0,
				'campus_id' => $campus_id,
				'campus_name' => isset($row['campus_name']) ? $row['campus_name'] : '',
				'user_id' => isset($row['user_id']) ? (int)$row['user_id'] : 0,
				'person_name' => $person_name,
				'date' => $date,
				'next_close_date' => $next_close,
				'can_close_sequential' => $sequential_close_ok,
			);

			if ($closed) {
				$close_type = isset($closed['close_type']) ? (string)$closed['close_type'] : '0';
				$txn = isset($closed['transaction_no']) ? $closed['transaction_no'] : null;
				$img = isset($closed['partialy_closed_image']) ? $closed['partialy_closed_image'] : '';
				$checked = isset($closed['checked_by']) ? $closed['checked_by'] : null;
				$unchecked = !$this->_is_checked($checked);
				$item['closed'] = true;
				$item['closed_status'] = '1';
				$item['closing_id'] = (int)$closed['id'];
				$item['campus_closing_id'] = $closed['campus_closing_id'];
				$item['closing_amount'] = (float)$closed['closed_amount'];
				$item['received_amount'] = isset($closed['receivable_amount'])
					? (float)$closed['receivable_amount']
					: (float)$closed['closed_amount'];
				$item['close_type'] = $close_type;
				$item['closed_by'] = $closed['closed_by'];
				$item['checked_by'] = $checked;
				$item['account_id'] = $closed['account_id'];
				$item['transaction_no'] = $txn;
				$item['partialy_closed_image'] = $img;
				$item['image_url'] = $this->_upload_url($img);
				$item['status_label'] = $this->_closing_status_label(true, $close_type, $txn);
				$item['accounts_status'] = $this->_accounts_status_label(true, $checked);
				$item['breakdown'] = null;
				$item['can_close_cash'] = false;
				$item['can_close_bank'] = false;
				$item['can_add_bank_details'] = ($close_type !== '2' && ($txn === null || $txn === ''));
				$item['can_edit_bank_details'] = ($close_type !== '2' && $txn !== null && $txn !== '' && $unchecked);
				// Legacy closingdetails updatenow — convert type while unverified
				$item['can_update_to_cash'] = $unchecked && !empty($flags['can_dailyclosing']) && $close_type !== '2';
				$item['can_update_to_bank'] = $unchecked && !empty($flags['can_dailybankclosing']) && $close_type !== '1';
				$item['can_update_to_paypro'] = $unchecked && (
					(!empty($flags['can_dailyclosing']) && $close_type === '1')
					|| (!empty($flags['can_dailybankclosing']) && ($close_type === '2' || $close_type === '3'))
				);
			} else {
				$bundle = $this->_campus_closing_bundle($campus_id, $date);
				$item['closed'] = false;
				$item['closed_status'] = '0';
				$item['closing_id'] = null;
				$item['campus_closing_id'] = null;
				$item['closing_amount'] = $bundle['total'];
				$item['received_amount'] = $bundle['total'];
				$item['breakdown'] = array(
					'fees' => $bundle['fee_amount'],
					'sales' => $bundle['sale_amount'],
					'asset_sales' => $bundle['asset_amount'],
					'loans' => $bundle['loan_amount'],
					'pos' => $bundle['pos_amount'],
				);
				$item['close_type'] = '0';
				$item['closed_by'] = '';
				$item['checked_by'] = '';
				$item['account_id'] = null;
				$item['transaction_no'] = null;
				$item['partialy_closed_image'] = '';
				$item['image_url'] = null;
				$item['status_label'] = 'OPEN';
				$item['accounts_status'] = null;
				$item['can_close_cash'] = $sequential_close_ok && !empty($flags['can_dailyclosing']);
				$item['can_close_bank'] = $sequential_close_ok && !empty($flags['can_dailybankclosing']);
				$item['can_add_bank_details'] = false;
				$item['can_edit_bank_details'] = false;
				$item['can_update_to_cash'] = false;
				$item['can_update_to_bank'] = false;
				$item['can_update_to_paypro'] = false;
			}
			$out[] = $item;
		}

		$this->_json(array(
			'success' => true,
			'date' => $date,
			'closings' => $out,
			'campus_last_closings' => $campus_last_closings,
			'campus_last_verified' => $campus_last_verified,
			'date_picker_min' => $this->_date_picker_min($campus_last_verified),
			'bank_accounts' => $bank_accounts,
			'flags' => $flags,
		));
	}

	/**
	 * Legacy: Closing::closenow
	 * POST close_day — body campus_id, date, close_type (1|2|3), receivable_amount?, fee_ids?, sale_ids?, loan_ids?
	 */
	public function close_day()
	{
		$this->_assert_section(array('dailyclosing','dailybankclosing'));
		$body = $this->_body();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$date = isset($body['date']) ? $body['date'] : date('Y-m-d');
		$close_type = isset($body['close_type']) ? (string)$body['close_type'] : '2';
		if ($campus_id <= 0) $this->_json(array('success' => false, 'message' => 'campus_id required'), 400);
		if (!in_array($close_type, array('1', '2', '3'), true)) {
			$this->_json(array('success' => false, 'message' => 'close_type must be 1 (Bank), 2 (Cash), or 3 (PayPro)'), 400);
		}
		if (!$this->_user_can_close_campus($campus_id)) {
			$this->_json(array('success' => false, 'message' => 'No closing access for this campus'), 403);
		}

		$flags = $this->_closing_flags();
		if ($close_type === '2' && empty($flags['can_dailyclosing'])) {
			$this->_json(array('success' => false, 'message' => 'No permission for cash closing'), 403);
		}
		if (($close_type === '1' || $close_type === '3') && empty($flags['can_dailybankclosing'])) {
			$this->_json(array('success' => false, 'message' => 'No permission for bank/PayPro closing'), 403);
		}

		$next_close = $this->_next_close_date($campus_id, $this->_campus_last_closings());
		if ($next_close !== null && $date !== $next_close) {
			$this->_json(array(
				'success' => false,
				'message' => 'Must close sequentially: next closing day for this campus is ' . $next_close,
			), 400);
		}

		$this->db->trans_start();
		$existing = $this->_closing_for_date($campus_id, $date, true);
		if ($existing) {
			$this->db->trans_complete();
			$this->_json(array(
				'success' => false,
				'message' => 'Closing already exists for this campus/date',
				'closing_id' => (int)$existing['id'],
			), 409);
		}

		$bundle = $this->_campus_closing_bundle($campus_id, $date);
		$total = isset($body['receivable_amount']) ? (float)$body['receivable_amount'] : $bundle['total'];
		$fee_ids = !empty($body['fee_ids']) ? $body['fee_ids'] : $bundle['fee_ids'];
		$sale_ids = !empty($body['sale_ids']) ? $body['sale_ids'] : $bundle['sale_ids'];
		$loan_ids = !empty($body['loan_ids']) ? $body['loan_ids'] : $bundle['loan_ids'];
		if (!is_array($fee_ids)) $fee_ids = array_filter(explode(',', (string)$fee_ids));
		if (!is_array($sale_ids)) $sale_ids = array_filter(explode(',', (string)$sale_ids));
		if (!is_array($loan_ids)) $loan_ids = array_filter(explode(',', (string)$loan_ids));
		$fee_ids = array_map('intval', $fee_ids);
		$sale_ids = array_map('intval', $sale_ids);
		$loan_ids = array_map('intval', $loan_ids);

		$day = date('d', strtotime($date));
		$month = date('m', strtotime($date));
		$year = date('Y', strtotime($date));
		$campus_closing_id = $this->_next_campus_closing_id($campus_id);

		if (count($fee_ids)) {
			$this->db->where_in('id', $fee_ids)->set('closing_id', $campus_closing_id)->update('payments');
			$merged = $this->db->query(
				"SELECT * FROM payments WHERE closing_id = ? AND merged_challan IS NOT NULL",
				array($campus_closing_id)
			)->result_array();
			foreach ($merged as $payment) {
				$this->db->set('closing_id', '0');
				$this->db->where('merged_challan', $payment['merged_challan']);
				$this->db->where('closing_id IS NULL', null, false);
				$this->db->update('payments');
			}
		}
		if (count($sale_ids) && $this->_table_exists('asset_sales')) {
			$this->db->where_in('id', $sale_ids)->set('closing_id', $campus_closing_id)->update('asset_sales');
		}
		if (count($loan_ids) && $this->_table_exists('loan_plan')) {
			$this->db->where_in('id', $loan_ids)->set('closing_id', $campus_closing_id)->update('loan_plan');
		}
		if ($this->_table_exists('products') && $this->_field_exists('products', 'closing_id')) {
			$yesterday = date('Y-m-d', strtotime($date . ' -1 day'));
			$pos_dates = array($date);
			if ($bundle['yest_closed']) $pos_dates[] = $yesterday;
			$this->db->set('closing_id', $campus_closing_id);
			$this->db->where('sold', 1);
			$this->db->where('campus_id', $campus_id);
			$this->db->where_in('sold_date', $pos_dates);
			if ($this->_field_exists('products', 'return_status')) {
				$this->db->group_start();
				$this->db->where('return_status', 0);
				$this->db->or_where('return_status IS NULL', null, false);
				$this->db->group_end();
			}
			$this->db->group_start();
			$this->db->where('closing_id IS NULL', null, false);
			$this->db->or_where('closing_id', '');
			$this->db->or_where('closing_id', '0');
			$this->db->group_end();
			$this->db->update('products');
		}

		$this->db->insert('closing_perday', array(
			'campus_id' => $campus_id,
			'for_day' => $day,
			'for_month' => $month,
			'for_year' => $year,
			'campus_closing_id' => $campus_closing_id,
			'closed_amount' => $total,
			'receivable_amount' => $total,
			'close_type' => $close_type,
			'closed_by' => $this->_actor_name(),
		));
		$inserted = $this->db->insert_id();
		$this->db->trans_complete();

		if ($this->db->trans_status() === FALSE) {
			$this->_json(array('success' => false, 'message' => 'Closing could not be saved'), 500);
		}
		$this->_json(array(
			'success' => true,
			'message' => 'Day closed',
			'closing_id' => (int)$inserted,
			'campus_closing_id' => $campus_closing_id,
			'close_type' => $close_type,
			'closed_amount' => $total,
		));
	}

	/**
	 * Legacy: Closing::add_closing_details
	 * POST add_closing_details — closing_id, account_id, transaction_no; proof_image filename OR multipart image
	 */
	public function add_closing_details()
	{
		$this->_assert_section(array('dailyclosing','dailybankclosing'));
		$body = $this->_body();
		$closing_id = (int)(isset($body['closing_id']) ? $body['closing_id'] : (isset($body['closingid']) ? $body['closingid'] : 0));
		$account_id = (int)(isset($body['account_id']) ? $body['account_id'] : 0);
		$trans_no = isset($body['transaction_no'])
			? $body['transaction_no']
			: (isset($body['trans_id']) ? $body['trans_id'] : '');
		if ($closing_id <= 0) $this->_json(array('success' => false, 'message' => 'closing_id required'), 400);
		if ($account_id <= 0) $this->_json(array('success' => false, 'message' => 'account_id required'), 400);
		if ($trans_no === '' || $trans_no === null) {
			$this->_json(array('success' => false, 'message' => 'transaction_no required'), 400);
		}

		$row = $this->db->query('SELECT * FROM closing_perday WHERE id = ? LIMIT 1', array($closing_id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Closing not found'), 404);
		if ((string)$row['close_type'] === '2') {
			$this->_json(array('success' => false, 'message' => 'Cash closings do not need bank details'), 400);
		}

		$image = $this->_upload_proof();
		if ($image === '' && !empty($body['proof_image'])) $image = $body['proof_image'];
		if ($image === '' && !empty($body['partialy_closed_image'])) $image = $body['partialy_closed_image'];

		$update = array(
			'account_id' => $account_id,
			'transaction_no' => $trans_no,
		);
		if ($image !== '') $update['partialy_closed_image'] = $image;
		$this->db->where('id', $closing_id)->update('closing_perday', $update);

		$this->_json(array(
			'success' => true,
			'message' => 'Closing bank details saved',
			'closing_id' => $closing_id,
			'partialy_closed_image' => $image !== '' ? $image : (isset($row['partialy_closed_image']) ? $row['partialy_closed_image'] : ''),
			'image_url' => $this->_upload_url($image !== '' ? $image : (isset($row['partialy_closed_image']) ? $row['partialy_closed_image'] : '')),
		));
	}

	/**
	 * Legacy: Closing::updatenow — change close_type while unverified
	 * POST update_closing_type — closing_id, close_type (1|2|3)
	 */
	public function update_closing_type()
	{
		$this->_assert_section(array('dailyclosing','dailybankclosing'));
		$body = $this->_body();
		$closing_id = (int)(isset($body['closing_id']) ? $body['closing_id'] : 0);
		$close_type = isset($body['close_type']) ? (string)$body['close_type'] : '';
		if ($closing_id <= 0) $this->_json(array('success' => false, 'message' => 'closing_id required'), 400);
		if (!in_array($close_type, array('1', '2', '3'), true)) {
			$this->_json(array('success' => false, 'message' => 'close_type must be 1|2|3'), 400);
		}

		$row = $this->db->query('SELECT * FROM closing_perday WHERE id = ? LIMIT 1', array($closing_id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Closing not found'), 404);
		if ($this->_is_checked(isset($row['checked_by']) ? $row['checked_by'] : null)) {
			$this->_json(array('success' => false, 'message' => 'Cannot change type of a verified closing'), 400);
		}
		if (!$this->_user_can_close_campus((int)$row['campus_id'])) {
			$this->_json(array('success' => false, 'message' => 'No closing access for this campus'), 403);
		}

		$flags = $this->_closing_flags();
		if ($close_type === '2' && empty($flags['can_dailyclosing'])) {
			$this->_json(array('success' => false, 'message' => 'No permission for cash closing'), 403);
		}
		if (($close_type === '1' || $close_type === '3') && empty($flags['can_dailybankclosing']) && empty($flags['can_dailyclosing'])) {
			$this->_json(array('success' => false, 'message' => 'No permission to update closing type'), 403);
		}

		$update = array('close_type' => $close_type);
		if ($close_type === '2') {
			$update['partialy_closed_image'] = null;
			$update['transaction_no'] = null;
			$update['account_id'] = null;
		}
		$this->db->where('id', $closing_id)->update('closing_perday', $update);

		$this->_json(array(
			'success' => true,
			'message' => 'Closing type updated',
			'closing_id' => $closing_id,
			'close_type' => $close_type,
		));
	}

	/**
	 * Legacy: Closing::viewclosing
	 * GET closing_detail?campus_id&date
	 * Returns full fee / asset / POS / sales / loan tables like closingdetails.php
	 */
	public function closing_detail()
	{
		$this->_assert_section(array('dailyclosing','dailybankclosing','view_campus_closings'));
		$campus_id = (int)$this->input->get('campus_id');
		$date = $this->input->get('date');
		if (!$date) $date = date('Y-m-d');
		if ($campus_id <= 0) $this->_json(array('success' => false, 'message' => 'campus_id required'), 400);

		$campusCols = 'campus_id, campus_name, campus_code';
		if ($this->_field_exists('campuses', 'logo')) $campusCols .= ', logo';
		$campus = $this->db->query(
			"SELECT {$campusCols} FROM campuses WHERE campus_id = ? LIMIT 1",
			array($campus_id)
		)->row_array();

		$closed = $this->_closing_for_date($campus_id, $date);
		$flags = $this->_closing_flags();
		$transfer_campuses = array();
		if (!empty($flags['can_dailyclosing'])) {
			$transfer_campuses = $this->db->query(
				'SELECT campus_id, campus_name FROM campuses ORDER BY campus_name ASC'
			)->result_array();
		}
		if ($closed) {
			$ccid = $closed['campus_closing_id'];
			$fees = $this->_closing_detail_fees_by_ccid($ccid);
			$assets = $this->_closing_detail_assets_by_ccid($campus_id, $ccid);
			$sales = $this->_closing_detail_sales_by_ccid($campus_id, $ccid);
			$loans = $this->_closing_detail_loans_by_ccid($ccid);
			$pos = $this->_pos_sales_by_closing($campus_id, $ccid);

			$fee_amount = 0.0;
			$fee_ids = array();
			foreach ($fees as $f) {
				$fee_amount += (float)$f['actual_amount'];
				$fee_ids[] = (int)$f['id'];
			}
			$asset_amount = 0.0;
			$sale_ids = array();
			foreach ($assets as $a) {
				$asset_amount += (float)$a['sale_amount'];
				$sale_ids[] = (int)$a['id'];
			}
			$sale_amount = 0.0;
			foreach ($sales as $s) {
				$sale_amount += isset($s['payment_amount']) ? (float)$s['payment_amount'] : 0;
			}
			$loan_amount = 0.0;
			$loan_ids = array();
			foreach ($loans as $l) {
				$loan_amount += (float)$l['amount_paid'];
				$loan_ids[] = (int)$l['id'];
			}
			$pos_amount = 0.0;
			foreach ($pos as $p) {
				$pos_amount += isset($p['sold_amount']) ? (float)$p['sold_amount'] : 0;
			}

			$img = isset($closed['partialy_closed_image']) ? $closed['partialy_closed_image'] : '';
			$closed['image_url'] = $this->_upload_url($img);

			$this->_json(array(
				'success' => true,
				'closed' => true,
				'date' => $date,
				'campus_id' => $campus_id,
				'campus_name' => $campus ? $campus['campus_name'] : '',
				'campus_logo' => $campus && !empty($campus['logo']) ? $this->_upload_url($campus['logo']) : null,
				'campus_closing_id' => $ccid,
				'closing' => $closed,
				'fees' => $fees,
				'asset_sales' => $assets,
				'sales' => $sales,
				'loans' => $loans,
				'pos' => $pos,
				'fee_ids' => $fee_ids,
				'sale_ids' => $sale_ids,
				'loan_ids' => $loan_ids,
				'breakdown' => array(
					'fees' => $fee_amount,
					'sales' => $sale_amount,
					'asset_sales' => $asset_amount,
					'loans' => $loan_amount,
					'pos' => $pos_amount,
				),
				'total' => (float)$closed['closed_amount'],
				'receivable_amount' => isset($closed['receivable_amount'])
					? (float)$closed['receivable_amount']
					: (float)$closed['closed_amount'],
				'can_transfer_fee' => false,
				'transfer_campuses' => array(),
			));
		}

		// Open day — use bundle lines, but enrich with joins for display
		$bundle = $this->_campus_closing_bundle($campus_id, $date);
		$fees = $bundle['fee_lines'];
		// Enrich fees with course/cnic if missing
		if (count($fees) && !isset($fees[0]['course_name'])) {
			$ids = $bundle['fee_ids'];
			if (count($ids)) {
				$enriched = $this->db->query(
					"SELECT payments.*, students.first_name, students.last_name, students.roll_no, students.cnic,
							courses.course_name
					 FROM payments
					 LEFT JOIN students ON students.student_id = payments.student_id
					 LEFT JOIN courses ON courses.course_id = students.course_id
					 WHERE payments.id IN (" . implode(',', array_map('intval', $ids)) . ")"
				)->result_array();
				if (count($enriched)) $fees = $enriched;
			}
		}

		$assets = array();
		if ($this->_table_exists('asset_sales') && count($bundle['sale_ids'])) {
			$ids = implode(',', array_map('intval', $bundle['sale_ids']));
			$sql = "SELECT asset_sales.*, asset_sales.sold_date AS sale_date";
			if ($this->_table_exists('product_names') && $this->_table_exists('products')) {
				$sql .= ", product_names.product_name
						 FROM asset_sales
						 LEFT JOIN products ON products.product_id = asset_sales.product_id
						 LEFT JOIN product_names ON product_names.product_name_id = products.product_name_id
						 WHERE asset_sales.id IN ({$ids})";
			} else {
				$sql .= " FROM asset_sales WHERE asset_sales.id IN ({$ids})";
			}
			$assets = $this->db->query($sql)->result_array();
		} else {
			$assets = $bundle['asset_lines'];
		}

		$sales = array();
		$sale_amount = (float)$bundle['sale_amount'];
		if ($this->_table_exists('sales') && $this->_table_exists('sales_payments')) {
			$yesterday = date('Y-m-d', strtotime($date . ' -1 day'));
			$yest_closed = $this->_closing_for_date($campus_id, $yesterday);
			$dates = array($date);
			if ($yest_closed) $dates[] = $yesterday;
			foreach ($dates as $d) {
				$rows = $this->db->query(
					"SELECT sales.*, sales_payments.payment_amount, people.first_name, people.last_name, people.phone_number
					 FROM sales
					 LEFT JOIN sales_payments ON sales_payments.sale_id = sales.sale_id
					 LEFT JOIN people ON people.person_id = sales.customer_id
					 WHERE sales.campus_id = ?
					   AND sales.sale_time >= ? AND sales.sale_time <= ?",
					array($campus_id, $d . ' 00:00:00', $d . ' 23:59:59')
				)->result_array();
				$sales = array_merge($sales, $rows);
			}
		}

		$loans = $bundle['loan_lines'];
		if (count($loans) && $this->_table_exists('loans') && !isset($loans[0]['cnic'])) {
			$ids = $bundle['loan_ids'];
			if (count($ids)) {
				$enriched = $this->db->query(
					"SELECT loan_plan.*, loan_plan.id AS id, loans.cash_given,
							users.first_name, users.last_name, users.father_name, users.cnic, users.mobile, users.emergency_no
					 FROM loan_plan
					 INNER JOIN loans ON loans.id = loan_plan.loan_id
					 INNER JOIN users ON users.user_id = loans.user_id
					 WHERE loan_plan.id IN (" . implode(',', array_map('intval', $ids)) . ")"
				)->result_array();
				if (count($enriched)) $loans = $enriched;
			}
		}

		$pos = $bundle['pos_lines'];
		$next_ccid = $this->_next_campus_closing_id($campus_id);

		$this->_json(array(
			'success' => true,
			'closed' => false,
			'date' => $date,
			'campus_id' => $campus_id,
			'campus_name' => $campus ? $campus['campus_name'] : '',
			'campus_logo' => $campus && !empty($campus['logo']) ? $this->_upload_url($campus['logo']) : null,
			'campus_closing_id' => $next_ccid,
			'closing' => null,
			'fees' => $fees,
			'asset_sales' => $assets,
			'sales' => $sales,
			'loans' => $loans,
			'pos' => $pos,
			'breakdown' => array(
				'fees' => $bundle['fee_amount'],
				'sales' => $sale_amount,
				'asset_sales' => $bundle['asset_amount'],
				'loans' => $bundle['loan_amount'],
				'pos' => $bundle['pos_amount'],
			),
			'total' => $bundle['total'],
			'receivable_amount' => $bundle['total'],
			'fee_ids' => $bundle['fee_ids'],
			'sale_ids' => $bundle['sale_ids'],
			'loan_ids' => $bundle['loan_ids'],
			'can_transfer_fee' => !empty($flags['can_dailyclosing']),
			'transfer_campuses' => $transfer_campuses,
		));
	}

	/** Legacy Closing::transfer_fee — transfer an open-day fee to another campus. */
	public function closing_transfer_fee()
	{
		$this->_assert_section('dailyclosing');
		$body = $this->_body();
		$fee_id = isset($body['fee_id']) ? (int)$body['fee_id'] : 0;
		$campus_id = isset($body['campus_id']) ? (int)$body['campus_id'] : 0;
		if ($fee_id <= 0 || $campus_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'Fee and destination campus are required'), 400);
		}

		$campus = $this->db->query('SELECT campus_id FROM campuses WHERE campus_id = ? LIMIT 1', array($campus_id))->row_array();
		if (!$campus) $this->_json(array('success' => false, 'message' => 'Selected campus was not found'), 404);

		$fee = $this->db->query('SELECT id, closing_id, merged_challan FROM payments WHERE id = ? LIMIT 1', array($fee_id))->row_array();
		if (!$fee) $this->_json(array('success' => false, 'message' => 'Fee record was not found'), 404);
		if (!empty($fee['closing_id'])) {
			$this->_json(array('success' => false, 'message' => 'A fee already included in a closing cannot be transferred'), 422);
		}

		$this->db->trans_start();
		if (!empty($fee['merged_challan'])) {
			$locked = $this->db->query(
				"SELECT COUNT(*) AS total FROM payments WHERE merged_challan = ? AND closing_id IS NOT NULL AND closing_id != '' AND closing_id != '0'",
				array($fee['merged_challan'])
			)->row_array();
			if (!empty($locked['total'])) {
				$this->db->trans_complete();
				$this->_json(array('success' => false, 'message' => 'This merged challan already contains a closed fee'), 422);
			}
			$this->db->where('merged_challan', $fee['merged_challan'])->update('payments', array('submitted_fee_campus_id' => $campus_id));
		} else {
			$this->db->where('id', $fee_id)->update('payments', array('submitted_fee_campus_id' => $campus_id));
		}
		$moved = (int)$this->db->affected_rows();
		$this->db->trans_complete();
		if ($this->db->trans_status() === false) {
			$this->_json(array('success' => false, 'message' => 'Could not transfer fee'), 500);
		}
		$this->_json(array('success' => true, 'moved' => $moved, 'message' => 'Fee transferred to selected campus'));
	}

	/**
	 * Legacy: Closing::accountsclosing
	 * GET closings_conciliation?from_date&to_date&campus_id&tag_type=
	 * tag_type empty/2 = ALL; tag_type=0 = Bank UNTagged
	 */
	public function closings_conciliation()
	{
		$this->_assert_section('closing_reconcile');
		$date = $this->input->get('date');
		if (!$date) $date = date('Y-m-d');
		$from = $this->input->get('from_date');
		$to = $this->input->get('to_date');
		if (!$from) $from = $date;
		if (!$to) $to = $date;
		$campus_id = $this->input->get('campus_id');
		$tag_type = $this->input->get('tag_type');
		if ($tag_type === null || $tag_type === '') $tag_type = '2';

		$flags = $this->_closing_flags();
		$campus_last_closings = $this->_campus_last_closings();
		$campus_last_verified = $this->_campus_last_verified();
		$bank_accounts = $this->_bank_accounts_rows();

		$campuses = array();
		if ($this->_table_exists('closing_persons')) {
			$campuses = $this->db->query(
				"SELECT campuses.campus_id, campuses.campus_name
				 FROM closing_persons
				 JOIN campuses ON campuses.campus_id = closing_persons.campus_id
				 GROUP BY closing_persons.campus_id
				 ORDER BY campuses.campus_name ASC"
			)->result_array();
		}

		$sql = "SELECT closing_perday.*, campuses.campus_name,
					bank_reconciliation_statement.credit AS brs_credit,
					bank_reconciliation_statement.description AS brs_description,
					bank_reconciliation_statement.id AS brs_id
				FROM closing_perday
				LEFT JOIN campuses ON campuses.campus_id = closing_perday.campus_id
				LEFT JOIN bank_reconciliation_statement
					ON bank_reconciliation_statement.closing_id = closing_perday.id
				WHERE STR_TO_DATE(CONCAT(closing_perday.for_year,'-',closing_perday.for_month,'-',closing_perday.for_day), '%Y-%m-%d') >= ?
				  AND STR_TO_DATE(CONCAT(closing_perday.for_year,'-',closing_perday.for_month,'-',closing_perday.for_day), '%Y-%m-%d') <= ?";
		$params = array($from, $to);
		if ($campus_id !== null && $campus_id !== '' && (int)$campus_id > 0) {
			$sql .= ' AND closing_perday.campus_id = ?';
			$params[] = (int)$campus_id;
		}
		if ((string)$tag_type === '0') {
			$sql .= ' AND (closing_perday.close_type = 1 AND bank_reconciliation_statement.closing_id IS NULL)';
		}
		$sql .= ' ORDER BY closing_perday.id DESC';
		$rows = $this->db->query($sql, $params)->result_array();

		$out = array();
		foreach ($rows as $r) {
			$close_type = isset($r['close_type']) ? (string)$r['close_type'] : '2';
			$checked = isset($r['checked_by']) ? $r['checked_by'] : null;
			$img = isset($r['partialy_closed_image']) ? $r['partialy_closed_image'] : '';
			$closing_date = sprintf(
				'%04d-%02d-%02d',
				(int)$r['for_year'],
				(int)$r['for_month'],
				(int)$r['for_day']
			);
			$next_verify = $this->_next_verify_date((int)$r['campus_id'], $campus_last_verified);
			// Legacy accountsclosingsheet: verify button only when closing_date === last_verified+1 (no Admin bypass)
			$sequential_ok = ($next_verify === null || $closing_date === $next_verify);
			$unchecked = !$this->_is_checked($checked);

			if ($close_type === '1') {
				$close_type_label = 'Bank Closed';
			} elseif ($close_type === '3') {
				$close_type_label = 'PayPro Closed';
			} else {
				$close_type_label = 'Cash Closed';
			}

			$can_verify_cash = $unchecked && $close_type === '2' && $sequential_ok;
			$can_verify_bank = $unchecked && $close_type === '1' && $img !== '' && $sequential_ok;
			$can_edit_amount = !empty($flags['can_conciliation_edit']) || !empty($flags['can_closing_amount_edit']);

			$out[] = array(
				'id' => (int)$r['id'],
				'campus_id' => (int)$r['campus_id'],
				'campus_name' => isset($r['campus_name']) ? $r['campus_name'] : '',
				'for_day' => $r['for_day'],
				'for_month' => $r['for_month'],
				'for_year' => $r['for_year'],
				'closing_date' => $closing_date,
				'campus_closing_id' => $r['campus_closing_id'],
				'receivable_amount' => isset($r['receivable_amount']) ? (float)$r['receivable_amount'] : (float)$r['closed_amount'],
				'closed_amount' => (float)$r['closed_amount'],
				'close_type' => $close_type,
				'close_type_label' => $close_type_label,
				'transaction_no' => isset($r['transaction_no']) ? $r['transaction_no'] : null,
				'account_id' => isset($r['account_id']) ? $r['account_id'] : null,
				'partialy_closed_image' => $img,
				'image_url' => $this->_upload_url($img),
				'closed_by' => isset($r['closed_by']) ? $r['closed_by'] : '',
				'checked_by' => $checked,
				'accounts_status' => $this->_accounts_status_label(true, $checked),
				'brs_credit' => isset($r['brs_credit']) ? $r['brs_credit'] : null,
				'brs_description' => isset($r['brs_description']) ? $r['brs_description'] : null,
				'can_verify_cash' => $can_verify_cash,
				'can_verify_bank' => $can_verify_bank,
				'can_edit_amount' => $can_edit_amount && $can_verify_cash,
			);
		}

		$this->_json(array(
			'success' => true,
			'date' => $date,
			'from_date' => $from,
			'to_date' => $to,
			'tag_type' => $tag_type,
			'rows' => $out,
			'campus_last_closings' => $campus_last_closings,
			'campus_last_verified' => $campus_last_verified,
			'campuses' => $campuses,
			'bank_accounts' => $bank_accounts,
			'flags' => $flags,
		));
	}

	/**
	 * Legacy: Closing::verify_closing_now
	 * POST verify_closing — closing_id; amount optional (cash path)
	 */
	public function verify_closing()
	{
		$this->_assert_section('closing_reconcile');
		$body = $this->_body();
		$id = (int)(isset($body['closing_id']) ? $body['closing_id'] : (isset($body['closingid']) ? $body['closingid'] : 0));
		if ($id <= 0 && !empty($body['campus_id']) && !empty($body['date'])) {
			$row = $this->_closing_for_date((int)$body['campus_id'], $body['date']);
			if ($row) $id = (int)$row['id'];
		}
		if ($id <= 0) $this->_json(array('success' => false, 'message' => 'closing_id required'), 400);

		$check = $this->db->query(
			"SELECT * FROM closing_perday WHERE id = ? AND (checked_by IS NULL OR checked_by = '' OR checked_by = '0') LIMIT 1",
			array($id)
		)->row_array();
		if (!$check) {
			$this->_json(array('success' => false, 'message' => 'Closing not found or already verified'), 404);
		}

		$close_type = (string)$check['close_type'];
		$flags = $this->_closing_flags();
		$amount = isset($body['amount']) ? (float)$body['amount'] : (float)$check['closed_amount'];
		$closing_date = $this->_closing_ymd_from_row($check);
		$this->_assert_sequential_verify((int)$check['campus_id'], $closing_date, $this->_campus_last_verified());

		if ($close_type === '1') {
			$tagged = false;
			if ($this->_table_exists('bank_reconciliation_statement')) {
				$brs = $this->db->query(
					'SELECT id FROM bank_reconciliation_statement WHERE closing_id = ? LIMIT 1',
					array($id)
				)->row_array();
				$tagged = (bool)$brs;
			}
			if (!$tagged) {
				$this->_json(array(
					'success' => false,
					'message' => 'Bank closing must be verified via tag_closing_bank (find and tag a bank deposit)',
				), 400);
			}
			$this->db->where('id', $id)->update('closing_perday', array(
				'checked_by' => '1',
				'created_at' => date('Y-m-d H:i:s'),
			));
			$this->_json(array('success' => true, 'message' => 'Closing verified successfully.', 'closing_id' => $id));
		}

		if ($close_type === '3') {
			$paid = true;
			if ($this->_table_exists('students_payments')) {
				$sp = $this->db->query(
					"SELECT transaction_status FROM students_payments WHERE closing_id = ? LIMIT 1",
					array($id)
				)->row_array();
				if ($sp && strtoupper((string)$sp['transaction_status']) !== 'PAID') {
					$paid = false;
				}
			}
			if (!$paid) {
				$this->_json(array('success' => false, 'message' => 'PayPro closing is not paid yet'), 400);
			}
			$this->db->where('id', $id)->update('closing_perday', array(
				'checked_by' => '1',
				'created_at' => date('Y-m-d H:i:s'),
			));
			$this->_json(array('success' => true, 'message' => 'Closing verified successfully.', 'closing_id' => $id));
		}

		// Cash path (close_type=2)
		if (isset($body['amount']) && empty($flags['can_conciliation_edit']) && empty($flags['is_admin'])) {
			$amount = (float)$check['closed_amount'];
		}

		if ($this->_table_exists('college_closing_rules')) {
			$rule = $this->db->query(
				'SELECT * FROM college_closing_rules WHERE campus_id = ? LIMIT 1',
				array((int)$check['campus_id'])
			)->row_array();
			$campus = $this->db->query(
				'SELECT campus_name FROM campuses WHERE campus_id = ? LIMIT 1',
				array((int)$check['campus_id'])
			)->row_array();
			if ($rule && !empty($rule['account_id'])) {
				$this->db->set('amount', 'amount + ' . $amount, false);
				$this->db->where('id', (int)$rule['account_id']);
				$this->db->update('accounts');

				$this->db->where('id', $id)->update('closing_perday', array(
					'closed_amount' => $amount,
					'created_at' => date('Y-m-d H:i:s'),
				));

				if ($this->_table_exists('transactions_history')) {
					$this->db->insert('transactions_history', array(
						'daily_closing_id' => $id,
						'to_account_id' => (int)$rule['account_id'],
						'amount' => $amount,
						'debit_credit' => 'D',
						'transaction_by' => $this->_actor_name(),
						'transaction_account_id' => (int)$rule['account_id'],
						'reason' => 'Funds Receive from Closing ' . $check['campus_closing_id'] . ' '
							. (isset($campus['campus_name']) ? $campus['campus_name'] : '') . ' '
							. $check['for_day'] . '-' . $check['for_month'] . '-' . $check['for_year'],
						'created_at' => date('Y-m-d H:i:s'),
					));
				}
			}
		}

		$this->db->where('id', $id)->update('closing_perday', array(
			'checked_by' => '1',
			'created_at' => date('Y-m-d H:i:s'),
		));
		$this->_json(array('success' => true, 'message' => 'Closing verified successfully.', 'closing_id' => $id));
	}

	/**
	 * Legacy: Closing::find_transactions
	 * POST find_closing_bank_transactions — closing_id, from_date, to_date, amount
	 */
	public function find_closing_bank_transactions()
	{
		$this->_assert_section('closing_reconcile');
		$body = $this->_body();
		$closing_id = (int)(isset($body['closing_id']) ? $body['closing_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
		$from_date = isset($body['from_date']) ? date('Y-m-d', strtotime($body['from_date'])) : date('Y-m-d');
		$to_date = isset($body['to_date']) ? date('Y-m-d', strtotime($body['to_date'])) : date('Y-m-d');
		$amount = isset($body['amount']) ? $body['amount'] : 0;
		if ($closing_id <= 0) $this->_json(array('success' => false, 'message' => 'closing_id required'), 400);

		$closing = $this->db->query('SELECT * FROM closing_perday WHERE id = ? LIMIT 1', array($closing_id))->row_array();
		if (!$closing) $this->_json(array('success' => false, 'message' => 'Closing not found'), 404);
		if (empty($closing['account_id'])) {
			$this->_json(array('success' => false, 'message' => 'Closing has no bank account set'), 400);
		}
		if (!$this->_table_exists('bank_reconciliation_statement')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}

		$amount_clean = str_replace(',', '', (string)$amount);
		$sql = "SELECT bank_reconciliation_statement.*, bank_reconciliation_statement.id AS tidx
				FROM bank_reconciliation_statement
				LEFT JOIN payments ON payments.statement_id = bank_reconciliation_statement.id
				WHERE bank_reconciliation_statement.trans_date >= ?
				  AND bank_reconciliation_statement.trans_date <= ?
				  AND bank_reconciliation_statement.account_id = ?
				  AND bank_reconciliation_statement.closing_id IS NULL
				  AND CONVERT(REPLACE(bank_reconciliation_statement.credit, ',', ''), SIGNED) = ?
				GROUP BY bank_reconciliation_statement.description
				ORDER BY bank_reconciliation_statement.trans_date ASC, bank_reconciliation_statement.id ASC";
		$entries = $this->db->query($sql, array(
			$from_date,
			$to_date,
			(int)$closing['account_id'],
			$amount_clean,
		))->result_array();

		$this->_json(array(
			'success' => true,
			'closing_id' => $closing_id,
			'account_id' => (int)$closing['account_id'],
			'from_date' => $from_date,
			'to_date' => $to_date,
			'amount' => $amount_clean,
			'entries' => $entries,
		));
	}

	/**
	 * Legacy: Closing::tag_bank_trans
	 * POST tag_closing_bank — closing_id, tag_id (BRS id)
	 */
	public function tag_closing_bank()
	{
		$this->_assert_section('closing_reconcile');
		$body = $this->_body();
		$tag_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : 0);
		$closing_id = (int)(isset($body['closing_id']) ? $body['closing_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
		if ($tag_id <= 0 || $closing_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'tag_id and closing_id required'), 400);
		}

		$bank = $this->db->query('SELECT * FROM bank_reconciliation_statement WHERE id = ?', array($tag_id))->row_array();
		$closing = $this->db->query('SELECT * FROM closing_perday WHERE id = ?', array($closing_id))->row_array();
		if (!$bank || !$closing) $this->_json(array('success' => false, 'message' => 'Record not found'), 404);
		if ($this->_is_checked(isset($closing['checked_by']) ? $closing['checked_by'] : null)) {
			$this->_json(array('success' => false, 'message' => 'Closing already verified'), 400);
		}
		$closing_date = $this->_closing_ymd_from_row($closing);
		$this->_assert_sequential_verify((int)$closing['campus_id'], $closing_date, $this->_campus_last_verified());

		$credit = (int)str_replace(',', '', (string)$bank['credit']);
		$closed_amt = (int)str_replace(',', '', number_format((float)$closing['closed_amount']));
		if ($credit < $closed_amt && $this->_table_exists('expenses')) {
			$this->db->insert('expenses', array(
				'campus_id' => $closing['campus_id'],
				'expense_category_id' => 122,
				'title' => 'Expense against Closing ' . $closing['campus_closing_id'],
				'date' => date('Y-m-d'),
				'amount' => $closed_amt - $credit,
				'purpose' => 'Expense due to Cash short in Closing',
				'actual_date' => date('Y-m-d H:i:s'),
				'image' => '',
				'paid_type' => 'bank',
				'approved_status' => '1',
				'add_by_id' => (int)$this->current_user['user_id'],
				'add_by' => $this->_actor_name(),
			));
		}
		$this->db->where('id', $tag_id)->update('bank_reconciliation_statement', array('closing_id' => $closing_id));
		$this->db->where('id', $closing_id)->update('closing_perday', array(
			'checked_by' => '1',
			'created_at' => date('Y-m-d H:i:s'),
		));
		$this->_json(array('success' => true, 'message' => 'Bank deposit tagged and closing verified', 'closing_id' => $closing_id));
	}

	/**
	 * Legacy: Closing::closing_person / add_closing_person
	 * GET/POST closing_persons
	 */
	public function closing_persons()
	{
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$user_id = (int)(isset($body['user_id']) ? $body['user_id'] : 0);
			$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
			if ($user_id <= 0 || $campus_id <= 0) {
				$this->_json(array('success' => false, 'message' => 'user_id and campus_id required'), 400);
			}
			$this->db->insert('closing_persons', array(
				'campus_id' => $campus_id,
				'user_id' => $user_id,
				'active_status' => 1,
				'created_at' => date('Y-m-d H:i:s'),
				'created_by' => $this->_actor_name(),
			));
			$this->_json(array('success' => true, 'id' => (int)$this->db->insert_id(), 'message' => 'Closing person added'));
		}
		$persons = $this->_closing_persons_rows(false);
		$this->_json(array('success' => true, 'persons' => $persons));
	}

	/**
	 * Legacy: Reports::PettyCashReport
	 * GET day_closing_report?date=
	 *
	 * This is deliberately a complete day sheet, not merely the two closing
	 * widgets. The legacy report is the source of truth for the sections below.
	 */
	public function day_closing_report()
	{
		$this->_assert_section('bank_reconciliation');
		$date = $this->input->get('date');
		if (!$date) $date = date('Y-m-d');

		$petty = array();
		if ($this->_table_exists('petty_cash_college_wise')) {
			$rows = $this->db->query(
				"SELECT petty_cash_college_wise.*, campuses.campus_name,
						users.first_name, users.last_name,
						designations.designation_name
				 FROM petty_cash_college_wise
				 LEFT JOIN campuses ON campuses.campus_id = petty_cash_college_wise.campus_id
				 LEFT JOIN users ON users.user_id = petty_cash_college_wise.assign_to
				 LEFT JOIN designations ON designations.designation_id = users.designation_id
				 WHERE petty_cash_college_wise.petty_status = '1'
				 ORDER BY campuses.campus_name ASC"
			)->result_array();
			foreach ($rows as $p) {
				$assign = (int)$p['assign_to'];
				$exp = $this->db->query(
					"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
					 WHERE add_by_id = ? AND DATE(actual_date) = ? AND paid_type = 'cash'",
					array($assign, $date)
				)->row_array();
				$recv = $this->db->query(
					"SELECT COALESCE(SUM(amount_given),0) AS amount FROM petty_cash_history
					 WHERE transaction_pettycash_account = ? AND DATE(created_at) = ? AND debit_credit = 'D'",
					array((int)$p['id'], $date)
				)->row_array();
				$sent = $this->db->query(
					"SELECT COALESCE(SUM(amount_given),0) AS amount FROM petty_cash_history
					 WHERE transaction_pettycash_account = ? AND DATE(created_at) = ? AND debit_credit = 'C'",
					array((int)$p['id'], $date)
				)->row_array();
				$before = $this->db->query(
					"SELECT COALESCE(SUM(CASE WHEN debit_credit = 'D' THEN amount_given ELSE -amount_given END),0) AS amount
					 FROM petty_cash_history WHERE transaction_pettycash_account = ? AND created_at < ?",
					array((int)$p['id'], $date . ' 00:00:00')
				)->row_array();
				$previousExpense = $this->db->query(
					"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
					 WHERE add_by_id = ? AND actual_date < ? AND paid_type = 'cash'",
					array($assign, $date . ' 00:00:00')
				)->row_array();
				$previousReversal = $this->_table_exists('cash_reversal') ? $this->db->query(
					"SELECT COALESCE(SUM(cash_reversal.amount),0) AS amount FROM cash_reversal
					 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
					 WHERE expenses.add_by_id = ? AND cash_reversal.created_at < ?",
					array($assign, $date . ' 00:00:00')
				)->row_array() : array('amount' => 0);
				$reversal = $this->_table_exists('cash_reversal') ? $this->db->query(
					"SELECT COALESCE(SUM(cash_reversal.amount),0) AS amount FROM cash_reversal
					 INNER JOIN expenses ON expenses.expense_id = cash_reversal.expense_id
					 WHERE expenses.add_by_id = ? AND DATE(cash_reversal.created_at) = ?",
					array($assign, $date)
				)->row_array() : array('amount' => 0);
				$p['opening_balance'] = (float)(isset($p['opening_balance']) ? $p['opening_balance'] : 0)
					+ (float)$before['amount'] - (float)$previousExpense['amount'] + (float)$previousReversal['amount'];
				$p['expenses'] = (float)(isset($exp['amount']) ? $exp['amount'] : 0);
				$p['received'] = (float)(isset($recv['amount']) ? $recv['amount'] : 0);
				$p['sent'] = (float)(isset($sent['amount']) ? $sent['amount'] : 0);
				$p['reversal'] = (float)(isset($reversal['amount']) ? $reversal['amount'] : 0);
				$p['closing_balance'] = $p['opening_balance'] + $p['received'] + $p['reversal'] - $p['sent'] - $p['expenses'];
				$p['live_balance'] = $this->_petty_live_balance((int)$p['id']);
				$p['assign_to_name'] = trim($p['first_name'] . ' ' . $p['last_name']);
				$petty[] = $p;
			}
		}

		$cashAccounts = array();
		if ($this->_table_exists('accounts') && $this->_table_exists('transactions_history')) {
			$cashAccounts = $this->db->query("SELECT * FROM accounts WHERE type = '0' ORDER BY account_name ASC")->result_array();
			foreach ($cashAccounts as &$account) {
				$id = (int)$account['id'];
				$opening = $this->db->query("SELECT COALESCE(SUM(CASE WHEN debit_credit = 'D' THEN amount ELSE -amount END),0) AS amount FROM transactions_history WHERE transaction_account_id = ? AND created_at < ?", array($id, $date . ' 00:00:00'))->row_array();
				$received = $this->db->query("SELECT COALESCE(SUM(amount),0) AS amount FROM transactions_history WHERE transaction_account_id = ? AND DATE(created_at) = ? AND debit_credit = 'D'", array($id, $date))->row_array();
				$sent = $this->db->query("SELECT COALESCE(SUM(amount),0) AS amount FROM transactions_history WHERE transaction_account_id = ? AND DATE(created_at) = ? AND debit_credit = 'C'", array($id, $date))->row_array();
				$account['opening_balance'] = (float)$opening['amount'];
				$account['received'] = (float)$received['amount'];
				$account['sent'] = (float)$sent['amount'];
				$account['balance'] = $account['opening_balance'] + $account['received'] - $account['sent'];
			}
			unset($account);
		}

		$bankAccounts = array();
		if ($this->_table_exists('accounts') && $this->_table_exists('bank_reconciliation_statement')) {
			$bankAccounts = $this->db->query("SELECT * FROM accounts WHERE type = '1' AND for_closing = '1' ORDER BY account_name ASC")->result_array();
			foreach ($bankAccounts as &$account) {
				$id = (int)$account['id'];
				$rows = $this->db->query("SELECT * FROM bank_reconciliation_statement WHERE account_id = ? AND trans_date = ? AND debit IS NOT NULL AND debit != ''", array($id, $date))->result_array();
				$future = $this->db->query("SELECT id FROM bank_reconciliation_statement WHERE account_id = ? AND trans_date > ? LIMIT 1", array($id, $date))->row_array();
				$tagged = 0; $untagged = 0; $expense = 0;
				foreach ($rows as $row) {
					$isTagged = !empty($row['payment_id']) || !empty($row['related_to']) || !empty($row['bank_transfer_id']) || !empty($row['expense_id']) || !empty($row['statement_id']) || !empty($row['closing_id']) || !empty($row['is_council_fee']) || !empty($row['paypro_id']) || !empty($row['salary_expense_ids']);
					if ($isTagged) $tagged++; else $untagged++;
					if (!empty($row['expense_id']) || !empty($row['salary_expense_ids'])) $expense += (float)str_replace(',', '', (string)$row['debit']);
				}
				$account['expense_today'] = $expense;
				$account['tagged_debits'] = count($rows) ? $tagged : ($future ? 0 : null);
				$account['untagged_debits'] = count($rows) ? $untagged : ($future ? 0 : null);
			}
			unset($account);
		}

		$courses = $this->_table_exists('courses') ? $this->db->query("SELECT course_id, course_name, course_code FROM courses WHERE status = '1' ORDER BY course_name ASC")->result_array() : array();
		$admissions = array();
		if ($this->_table_exists('payments') && $this->_table_exists('students') && $this->_table_exists('classes') && $this->_table_exists('campuses')) {
			$campuses = $this->db->query("SELECT campus_id, campus_name FROM campuses WHERE status = '1' AND roll_no_code IS NOT NULL ORDER BY campus_name ASC")->result_array();
			foreach ($campuses as $campus) {
				$counts = array();
				foreach ($courses as $course) $counts[(int)$course['course_id']] = 0;
				$students = $this->db->query("SELECT DISTINCT payments.student_id, students.course_id FROM payments INNER JOIN students ON students.student_id = payments.student_id INNER JOIN classes ON classes.class_id = students.class_id WHERE payments.actual_paid_date = ? AND payments.paid = '1' AND classes.campus_id = ?", array($date, (int)$campus['campus_id']))->result_array();
				foreach ($students as $student) {
					$paidCount = $this->db->query("SELECT COUNT(*) AS total FROM payments WHERE student_id = ? AND paid = '1'", array((int)$student['student_id']))->row_array();
					if ((int)$paidCount['total'] === 1 && isset($counts[(int)$student['course_id']])) $counts[(int)$student['course_id']]++;
				}
				$campus['counts'] = $counts;
				$admissions[] = $campus;
			}
		}

		$discounts = $this->_day_closing_student_rows('discounts_approval', 'discounts_approval.created_at', $date, "discounts_approval.status = '1'", 'discounts_approval.student_id');
		$struck = $this->_day_closing_student_rows('struckofdetails_students', 'struckofdetails_students.created_at', $date, "struckofdetails_students.status = '1'", 'struckofdetails_students.student_id', 'struckofdetails_students.id DESC', true);
		$revived = $this->_day_closing_student_rows('payments', 'payments.actual_paid_date', $date, "payments.paid = '1' AND payments.payment_comment = 'Re-Admission Fee'", 'payments.student_id');
		$feeRequests = array();
		if ($this->_table_exists('update_payment_requests')) {
			$feeRequests = $this->db->query("SELECT update_payment_requests.*, students.first_name, students.last_name, students.roll_no, campuses.campus_name FROM update_payment_requests INNER JOIN students ON students.student_id = update_payment_requests.student_id INNER JOIN classes ON classes.class_id = students.class_id INNER JOIN campuses ON campuses.campus_id = classes.campus_id WHERE update_payment_requests.update_date >= ? AND update_payment_requests.update_date <= ? AND update_payment_requests.ok_by_admin = 1 ORDER BY update_payment_requests.update_date DESC", array($date . ' 00:00:00', $date . ' 23:59:59'))->result_array();
		}
		$studentRequestCount = 0;
		if ($this->_table_exists('update_student_requests')) {
			$row = $this->db->query("SELECT COUNT(*) AS total FROM update_student_requests WHERE update_date >= ? AND update_date <= ?", array($date . ' 00:00:00', $date . ' 23:59:59'))->row_array();
			$studentRequestCount = (int)$row['total'];
		}
		$payproUntagged = 0;
		if ($this->_table_exists('students_payments')) {
			$row = $this->db->query("SELECT COUNT(*) AS total FROM students_payments WHERE transaction_status = 'PAID' AND settlement_id IS NULL AND created_on <= ?", array($date))->row_array();
			$payproUntagged = (int)$row['total'];
		}

		$attendance = array();
		if ($this->_table_exists('users') && $this->_table_exists('campuses') && $this->_table_exists('machine_data') && $this->_table_exists('attendence')) {
			$attendance = $this->db->query("SELECT c.campus_id, c.campus_name, COUNT(DISTINCT u.user_id) AS total, COUNT(DISTINCT CASE WHEN a.id IS NOT NULL THEN u.user_id END) AS present FROM campuses c INNER JOIN users u ON u.campus_id = c.campus_id AND u.status = '1' INNER JOIN machine_data md ON md.teacher_student_id = u.user_id AND md.type = 'teacher' LEFT JOIN attendence a ON a.machine_user_id = md.machine_id AND a.time >= ? AND a.time <= ? GROUP BY c.campus_id, c.campus_name ORDER BY c.campus_name ASC", array($date . ' 00:00:00', $date . ' 23:59:59'))->result_array();
			foreach ($attendance as &$row) $row['absent'] = max(0, (int)$row['total'] - (int)$row['present']);
			unset($row);
		}

		$campusTotals = array();
		if ($this->_table_exists('campuses') && $this->_table_exists('payments')) {
			$campusTotals = $this->db->query("SELECT c.campus_id, c.campus_name, COALESCE(SUM(CASE WHEN p.paid = '1' AND p.actual_paid_date = ? THEN p.actual_amount ELSE 0 END),0) AS recovery FROM campuses c LEFT JOIN payments p ON p.submitted_fee_campus_id = c.campus_id WHERE c.status = '1' GROUP BY c.campus_id, c.campus_name ORDER BY c.campus_name ASC", array($date))->result_array();
			foreach ($campusTotals as &$row) $row['expense'] = 0;
			unset($row);
		}

		$closings = array();
		foreach ($this->_closing_persons_rows(true) as $row) {
			$campus_id = (int)$row['campus_id'];
			$closed = $this->_closing_for_date($campus_id, $date);
			$closings[] = array(
				'campus_id' => $campus_id,
				'campus_name' => isset($row['campus_name']) ? $row['campus_name'] : '',
				'closed' => (bool)$closed,
				'closing_amount' => $closed
					? (float)$closed['closed_amount']
					: $this->_campus_closing_bundle($campus_id, $date)['total'],
				'closing_id' => $closed ? (int)$closed['id'] : null,
				'checked_by' => $closed ? $closed['checked_by'] : null,
				'closed_by' => $closed ? $closed['closed_by'] : null,
			);
		}

		$this->_json(array(
			'success' => true,
			'date' => $date,
			'report' => array(
				'petty' => $petty,
				'closings' => $closings,
				'cash_accounts' => $cashAccounts,
				'bank_accounts' => $bankAccounts,
				'courses' => $courses,
				'admissions' => $admissions,
				'paypro_untagged' => $payproUntagged,
				'discounts' => $discounts,
				'struck_students' => $struck,
				'revived_students' => $revived,
				'student_request_count' => $studentRequestCount,
				'fee_requests' => $feeRequests,
				'attendance' => $attendance,
				'campus_totals' => $campusTotals,
			),
		));
	}

	private function _day_closing_student_rows($table, $dateColumn, $date, $where, $studentColumn, $order = '', $groupStudent = false)
	{
		if (!$this->_table_exists($table) || !$this->_table_exists('students') || !$this->_table_exists('classes') || !$this->_table_exists('courses') || !$this->_table_exists('campuses')) return array();
		$sql = "SELECT {$table}.*, students.first_name, students.last_name, students.roll_no, students.mobile, courses.course_name, campuses.campus_name
			FROM {$table}
			INNER JOIN students ON students.student_id = {$studentColumn}
			INNER JOIN classes ON classes.class_id = students.class_id
			INNER JOIN courses ON courses.course_id = students.course_id
			INNER JOIN campuses ON campuses.campus_id = classes.campus_id
			WHERE {$where} AND {$dateColumn} >= ? AND {$dateColumn} <= ?";
		if ($groupStudent) $sql .= " GROUP BY {$studentColumn}";
		if ($order !== '') $sql .= " ORDER BY {$order}";
		return $this->db->query($sql, array($date . ' 00:00:00', $date . ' 23:59:59'))->result_array();
	}

	/* ===================== Phase 3 — bank recon / PayPro ===================== */

	/* ─── Bank statement reconciliation helpers ─── */

	private function _brs_num($v)
	{
		if ($v === null || $v === '') return 0.0;
		$s = str_replace(array(',', ' '), '', (string)$v);
		if ($s === '' || $s === '-' || strtoupper($s) === 'NULL') return 0.0;
		return (float)$s;
	}

	private function _brs_empty($v)
	{
		return $v === null || $v === '' || $v === '0' || $v === 0 || $v === 'NULL';
	}

	/** SQL expression matching {@see _brs_is_tagged_row} for list filters + counts. */
	private function _brs_is_tagged_sql($alias = 'brs')
	{
		$a = $alias;
		$parts = array();
		$intCols = array(
			'expense_id', 'closing_id', 'bank_transfer_id', 'paypro_id', 'statement_id',
			'profit_distribution_id', 'loan_id', 'reversal_payroll_trans_id', 'reversal_payroll_id',
			'payment_id', 'related_to',
		);
		foreach ($intCols as $c) {
			$parts[] = "({$a}.{$c} IS NOT NULL AND {$a}.{$c} != '' AND {$a}.{$c} != 0)";
		}
		$parts[] = "({$a}.salary_expense_ids IS NOT NULL AND TRIM({$a}.salary_expense_ids) != '' AND {$a}.salary_expense_ids != '0')";
		$parts[] = "({$a}.is_council_fee IS NOT NULL AND {$a}.is_council_fee != '' AND {$a}.is_council_fee != 0)";
		if ($this->_table_exists('payments')) {
			$parts[] = "EXISTS (SELECT 1 FROM payments p WHERE p.statement_id = {$a}.id LIMIT 1)";
		}
		return '(' . implode(' OR ', $parts) . ')';
	}

	/** Shared FROM/WHERE for bank statement list + count. */
	private function _brs_statement_from_sql($from, $to, $account_id, $tagged)
	{
		$sql = " FROM bank_reconciliation_statement brs
			 LEFT JOIN accounts ON accounts.id = brs.account_id
			 WHERE brs.trans_date >= ? AND brs.trans_date <= ?";
		$params = array($from, $to);
		if ($account_id !== null && $account_id !== '') {
			$ids = array_filter(array_map('intval', explode(',', (string)$account_id)));
			if (count($ids) === 1) {
				$sql .= ' AND brs.account_id = ?';
				$params[] = $ids[0];
			} elseif (count($ids) > 1) {
				$sql .= ' AND brs.account_id IN (' . implode(',', $ids) . ')';
			}
		}
		if ($tagged === '0' || $tagged === 0) {
			$sql .= ' AND NOT ' . $this->_brs_is_tagged_sql('brs');
		} elseif ($tagged === '1' || $tagged === 1) {
			$sql .= ' AND ' . $this->_brs_is_tagged_sql('brs');
		}
		return array($sql, $params);
	}

	private function _brs_expense_categories()
	{
		if (!$this->_table_exists('expense_category')) return array();
		return $this->db->query(
			'SELECT expense_category_id, name, sub_of FROM expense_category ORDER BY name ASC'
		)->result_array();
	}

	private function _brs_campuses()
	{
		if (!$this->_table_exists('campuses')) return array();
		return $this->db->query(
			'SELECT campus_id, campus_name FROM campuses WHERE status = 1 ORDER BY campus_name ASC'
		)->result_array();
	}

	private function _brs_is_tagged_row($row, $has_payment = false)
	{
		if ($has_payment) return true;
		if (!$this->_brs_empty(isset($row['expense_id']) ? $row['expense_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['salary_expense_ids']) ? $row['salary_expense_ids'] : null)) return true;
		if (!$this->_brs_empty(isset($row['closing_id']) ? $row['closing_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['bank_transfer_id']) ? $row['bank_transfer_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['paypro_id']) ? $row['paypro_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['statement_id']) ? $row['statement_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['is_council_fee']) ? $row['is_council_fee'] : null)) return true;
		if (!$this->_brs_empty(isset($row['profit_distribution_id']) ? $row['profit_distribution_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['loan_id']) ? $row['loan_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['reversal_payroll_trans_id']) ? $row['reversal_payroll_trans_id'] : null)) return true;
		if (!$this->_brs_empty(isset($row['reversal_payroll_id']) ? $row['reversal_payroll_id'] : null)) return true;
		$related = isset($row['related_to']) ? $row['related_to'] : 0;
		if ($related !== null && $related !== '' && (int)$related !== 0) return true;
		return false;
	}

	private function _brs_payment_rows($brs_id)
	{
		if (!$this->_table_exists('payments') || (int)$brs_id <= 0) return array();
		// Legacy bank_statement.php — payments PK is `id` (not payment_id)
		return $this->db->query(
			"SELECT payments.id, payments.actual_amount, payments.challan_no,
					payments.paid_challans, payments.tid_no, payments.paid_date, payments.contract_id,
					students.first_name, students.last_name, students.roll_no, students.cnic, students.mobile,
					students.emergency_no, students.father_name,
					campuses.campus_name, classes.name AS class_name, courses.course_name
			 FROM payments
			 INNER JOIN students ON students.student_id = payments.student_id
			 LEFT JOIN classes ON classes.class_id = students.class_id
			 LEFT JOIN campuses ON campuses.campus_id = classes.campus_id
			 LEFT JOIN courses ON courses.course_id = students.course_id
			 WHERE payments.statement_id = ?
			 LIMIT 50",
			array((int)$brs_id)
		)->result_array();
	}

	private function _brs_enrich_entry($row)
	{
		$id = (int)$row['id'];
		$debit = $this->_brs_num(isset($row['debit']) ? $row['debit'] : 0);
		$credit = $this->_brs_num(isset($row['credit']) ? $row['credit'] : 0);
		$payments = $this->_brs_payment_rows($id);
		$has_payment = count($payments) > 0;
		$is_tagged = $this->_brs_is_tagged_row($row, $has_payment);

		$account_title = isset($row['account_title']) ? $row['account_title'] : '';
		$account_name = isset($row['account_name']) ? $row['account_name'] : '';
		$bank_label = trim($account_title . ' ' . $account_name);

		$relate = array(
			'relate_type' => 'none',
			'relate_label' => '',
			'relate_detail' => array(),
			'untag_type' => null,
		);

		if ($has_payment) {
			$detail = array();
			foreach ($payments as $p) {
				$detail[] = array(
					'id' => isset($p['id']) ? (int)$p['id'] : 0,
					'challan_no' => !empty($p['paid_challans']) ? $p['paid_challans'] : $p['challan_no'],
					'amount' => isset($p['actual_amount']) ? $p['actual_amount'] : 0,
					'tid_no' => $p['tid_no'],
					'paid_date' => $p['paid_date'],
					'roll_no' => $p['roll_no'],
					'name' => trim((isset($p['first_name']) ? $p['first_name'] : '') . ' ' . (isset($p['last_name']) ? $p['last_name'] : '')),
					'cnic' => isset($p['cnic']) ? $p['cnic'] : '',
					'mobile' => isset($p['mobile']) ? $p['mobile'] : '',
					'campus_name' => $p['campus_name'],
					'class_name' => $p['class_name'],
					'course_name' => $p['course_name'],
				);
			}
			$relate = array(
				'relate_type' => 'payment',
				'relate_label' => 'Fee payment',
				'relate_detail' => $detail,
				'untag_type' => 'payment',
			);
		} elseif (!$this->_brs_empty(isset($row['expense_id']) ? $row['expense_id'] : null)) {
			$expense = null;
			if ($this->_table_exists('expenses')) {
				$expense = $this->db->query(
					"SELECT expenses.*, expense_category.name AS category_name, campuses.campus_name
					 FROM expenses
					 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
					 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
					 WHERE expenses.expense_id = ? LIMIT 1",
					array((int)$row['expense_id'])
				)->row_array();
			}
			$is_council = !$this->_brs_empty(isset($row['is_council_fee']) ? $row['is_council_fee'] : null);
			$relate = array(
				'relate_type' => $is_council ? 'council_fee' : 'expense',
				'relate_label' => $is_council ? 'Council fee expense' : 'Expense',
				'relate_detail' => $expense ? array(
					'category' => isset($expense['category_name']) ? $expense['category_name'] : '',
					'campus_name' => isset($expense['campus_name']) ? $expense['campus_name'] : '',
					'title' => isset($expense['title']) ? $expense['title'] : '',
					'purpose' => isset($expense['purpose']) ? $expense['purpose'] : '',
					'amount' => isset($expense['amount']) ? $expense['amount'] : '',
					'add_by' => isset($expense['add_by']) ? $expense['add_by'] : '',
					'expense_id' => (int)$row['expense_id'],
				) : array('expense_id' => (int)$row['expense_id']),
				'untag_type' => 'expense',
			);
		} elseif (!$this->_brs_empty(isset($row['bank_transfer_id']) ? $row['bank_transfer_id'] : null)) {
			$other = $this->db->query(
				"SELECT brs.*, accounts.account_name, accounts.account_title
				 FROM bank_reconciliation_statement brs
				 LEFT JOIN accounts ON accounts.id = brs.account_id
				 WHERE brs.id = ? LIMIT 1",
				array((int)$row['bank_transfer_id'])
			)->row_array();
			$other_credit = $other ? $this->_brs_num($other['credit']) : 0;
			$relate = array(
				'relate_type' => 'bank',
				'relate_label' => ($other && $other_credit > 0) ? 'Transferred to account' : 'Received from account',
				'relate_detail' => $other ? array(
					'account_name' => isset($other['account_name']) ? $other['account_name'] : '',
					'account_title' => isset($other['account_title']) ? $other['account_title'] : '',
					'trans_date' => $other['trans_date'],
					'debit' => $other['debit'],
					'credit' => $other['credit'],
					'related_id' => (int)$row['bank_transfer_id'],
				) : array(),
				'untag_type' => 'bank',
			);
		} elseif (!$this->_brs_empty(isset($row['statement_id']) ? $row['statement_id'] : null) && $this->_table_exists('transactions_history')) {
			$join_col = ($credit <= 0) ? 'to_account_id' : 'from_account_id';
			$tx = $this->db->query(
				"SELECT th.*, th.amount AS trans_amount, accounts.account_name, accounts.account_title
				 FROM transactions_history th
				 LEFT JOIN accounts ON accounts.id = th.{$join_col}
				 WHERE th.id = ? LIMIT 1",
				array((int)$row['statement_id'])
			)->row_array();
			$relate = array(
				'relate_type' => ($credit <= 0) ? 'cash' : 'cash_deposit',
				'relate_label' => ($credit <= 0) ? 'Cash withdrawal' : 'Cash deposit',
				'relate_detail' => $tx ? array(
					'account_name' => isset($tx['account_name']) ? $tx['account_name'] : '',
					'date' => !empty($tx['created_at']) ? date('Y-m-d', strtotime($tx['created_at'])) : '',
					'amount' => isset($tx['trans_amount']) ? $tx['trans_amount'] : '',
					'reason' => isset($tx['reason']) ? $tx['reason'] : '',
					'history_id' => (int)$row['statement_id'],
				) : array('history_id' => (int)$row['statement_id']),
				'untag_type' => 'entry',
			);
		} elseif (!$this->_brs_empty(isset($row['closing_id']) ? $row['closing_id'] : null)) {
			$closing = null;
			if ($this->_table_exists('closing_perday')) {
				$closing = $this->db->query(
					"SELECT closing_perday.*, campuses.campus_name
					 FROM closing_perday
					 LEFT JOIN campuses ON campuses.campus_id = closing_perday.campus_id
					 WHERE closing_perday.id = ? LIMIT 1",
					array((int)$row['closing_id'])
				)->row_array();
			}
			$relate = array(
				'relate_type' => 'closing',
				'relate_label' => 'Closing deposit',
				'relate_detail' => $closing ? array(
					'campus_name' => $closing['campus_name'],
					'campus_closing_id' => $closing['campus_closing_id'],
					'amount' => isset($row['credit']) ? $row['credit'] : '',
					'closing_id' => (int)$row['closing_id'],
				) : array('closing_id' => (int)$row['closing_id']),
				'untag_type' => 'closing',
			);
		} elseif (!$this->_brs_empty(isset($row['is_council_fee']) ? $row['is_council_fee'] : null)) {
			$relate = array(
				'relate_type' => 'council_fee',
				'relate_label' => 'Council fee (not tagged)',
				'relate_detail' => array('message' => 'Selected as Council Fee Not Tagged'),
				'untag_type' => 'council_fee',
			);
		} elseif (!$this->_brs_empty(isset($row['paypro_id']) ? $row['paypro_id'] : null)) {
			$pp = null;
            $row['tagged_amount'] = $this->_brs_num($row['credit']);
            $channel_tag = $this->_table_exists('paypro_bank_channel_tags') ? $this->db->get_where('paypro_bank_channel_tags',array('bank_trans_id'=>$row['id']))->row_array() : array();
			if ($this->_table_exists('pay_pro_settlement')) {
				$pp = $this->db->query(
					'SELECT * FROM pay_pro_settlement WHERE id = ? LIMIT 1',
					array((int)$row['paypro_id'])
				)->row_array();
			}
			$relate = array(
				'relate_type' => 'pay_pro',
				'relate_label' => 'PayPro settlement',
				'relate_detail' => $pp ? array(
					'settlement_date' => $pp['settlement_date'],
                    'paid_via' => isset($channel_tag['paid_via']) ? $channel_tag['paid_via'] : 'Legacy channel not recorded',
					'tagged_credit' => isset($row['credit']) ? $row['credit'] : '',
					'paid_amount' => $pp['paid_amount'],
					'link_amount' => $pp['link_amount'],
					'card_amount' => $pp['card_amount'],
					'total_amount' => $pp['total_amount'],
					'paypro_id' => (int)$row['paypro_id'],
				) : array('paypro_id' => (int)$row['paypro_id']),
				'untag_type' => 'paypro',
			);
		} elseif (!$this->_brs_empty(isset($row['salary_expense_ids']) ? $row['salary_expense_ids'] : null)) {
			$salaries = array();
			if ($this->_table_exists('expenses')) {
				$salaries = $this->db->query(
					"SELECT expenses.expense_id, expenses.amount, expenses.add_by, expenses.title,
							expense_category.name AS category_name, campuses.campus_name
					 FROM expenses
					 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
					 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
					 WHERE expenses.bank_statement_id = ?",
					array($id)
				)->result_array();
			}
			$relate = array(
				'relate_type' => 'expense_tag',
				'relate_label' => 'Salary expense',
				'relate_detail' => array('expenses' => $salaries, 'salary_expense_ids' => $row['salary_expense_ids']),
				'untag_type' => 'salary_expense',
			);
		} elseif (!$this->_brs_empty(isset($row['profit_distribution_id']) ? $row['profit_distribution_id'] : null)) {
			$entry = null;
			if ($this->_table_exists('profit_distribution')) {
				$entry = $this->db->query(
					"SELECT profit_distribution.*, campuses.campus_name, users.first_name, users.last_name
					 FROM profit_distribution
					 LEFT JOIN campuses ON campuses.campus_id = profit_distribution.campus_id
					 LEFT JOIN users ON users.user_id = profit_distribution.user_id
					 WHERE profit_distribution_id = ? LIMIT 1",
					array((int)$row['profit_distribution_id'])
				)->row_array();
			}
			$relate = array(
				'relate_type' => 'share_distribution',
				'relate_label' => 'Share profit distribution',
				'relate_detail' => $entry ? array(
					'name' => trim((isset($entry['first_name']) ? $entry['first_name'] : '') . ' ' . (isset($entry['last_name']) ? $entry['last_name'] : '')),
					'from_date' => $entry['from_date'],
					'to_date' => $entry['to_date'],
					'campus_name' => $entry['campus_name'],
					'amount' => $entry['amount'],
					'profit_distribution_id' => (int)$row['profit_distribution_id'],
				) : array(),
				'untag_type' => 'profit',
			);
		} elseif (!$this->_brs_empty(isset($row['loan_id']) ? $row['loan_id'] : null)) {
			$entry = null;
			if ($this->_table_exists('loans')) {
				$entry = $this->db->query(
					"SELECT loans.*, users.first_name, users.last_name, expenses.date AS expense_date
					 FROM loans
					 LEFT JOIN users ON users.user_id = loans.user_id
					 LEFT JOIN expenses ON expenses.loan_id = loans.id
					 WHERE loans.id = ? LIMIT 1",
					array((int)$row['loan_id'])
				)->row_array();
			}
			$relate = array(
				'relate_type' => 'tag_loan',
				'relate_label' => 'Loan',
				'relate_detail' => $entry ? array(
					'loan_id' => (int)$entry['id'],
					'name' => trim((isset($entry['first_name']) ? $entry['first_name'] : '') . ' ' . (isset($entry['last_name']) ? $entry['last_name'] : '')),
					'amount' => $entry['cash_given'],
					'months' => $entry['months_approved'],
					'expense_date' => isset($entry['expense_date']) ? $entry['expense_date'] : '',
				) : array('loan_id' => (int)$row['loan_id']),
				'untag_type' => 'loan',
			);
		} elseif (!$this->_brs_empty(isset($row['reversal_payroll_trans_id']) ? $row['reversal_payroll_trans_id'] : null)
			|| !$this->_brs_empty(isset($row['reversal_payroll_id']) ? $row['reversal_payroll_id'] : null)) {
			$src = null;
			$payroll = null;
			if (!$this->_brs_empty(isset($row['reversal_payroll_trans_id']) ? $row['reversal_payroll_trans_id'] : null)) {
				$src = $this->db->query(
					"SELECT brs.*, accounts.account_name
					 FROM bank_reconciliation_statement brs
					 LEFT JOIN accounts ON accounts.id = brs.account_id
					 WHERE brs.id = ? LIMIT 1",
					array((int)$row['reversal_payroll_trans_id'])
				)->row_array();
			}
			if ($this->_table_exists('payroll') && !$this->_brs_empty(isset($row['reversal_payroll_id']) ? $row['reversal_payroll_id'] : null)) {
				$payroll = $this->db->query(
					"SELECT payroll.*, users.first_name, users.last_name
					 FROM payroll
					 LEFT JOIN users ON users.user_id = payroll.user_id
					 WHERE payroll.id = ? LIMIT 1",
					array((int)$row['reversal_payroll_id'])
				)->row_array();
			}
			$relate = array(
				'relate_type' => 'salary_reverse',
				'relate_label' => 'Salary reverse',
				'relate_detail' => array(
					'account_name' => $src ? $src['account_name'] : '',
					'amount' => $src ? $src['debit'] : '',
					'person' => $payroll ? trim($payroll['first_name'] . ' ' . $payroll['last_name']) : '',
					'month' => $payroll ? ($payroll['payroll_year'] . '-' . $payroll['payroll_month']) : '',
					'salary' => $payroll ? $payroll['earned_salary'] : '',
				),
				'untag_type' => 'salary_reverse',
			);
		}

		$can_tag_debit = array();
		$can_tag_credit = array();
		if (!$is_tagged) {
			if ($debit > 0 && $credit <= 0) {
				$can_tag_debit = array('expense', 'bank', 'cash', 'council_fee', 'expense_tag', 'share_distribution', 'tag_loan');
			}
			if ($credit > 0) {
				$can_tag_credit = array('pay_pro', 'cash_deposit', 'salary_reverse');
			}
		}

		return array(
			'id' => $id,
			'trans_id' => $id,
			'statement_no' => isset($row['statement_no']) ? $row['statement_no'] : null,
			'account_id' => isset($row['account_id']) ? (int)$row['account_id'] : 0,
			'account_name' => $account_name,
			'account_title' => $account_title,
			'bank_name' => $bank_label,
			'trans_date' => isset($row['trans_date']) ? $row['trans_date'] : '',
			'description' => isset($row['description']) ? $row['description'] : '',
			'reference_no' => isset($row['reference_no']) ? $row['reference_no'] : '',
			'transaction_type' => trim((isset($row['description']) ? $row['description'] : '') . ' ' . (isset($row['reference_no']) ? $row['reference_no'] : '')),
			'debit' => isset($row['debit']) ? $row['debit'] : '',
			'credit' => isset($row['credit']) ? $row['credit'] : '',
			'debit_num' => $debit,
			'credit_num' => $credit,
			'balance' => isset($row['balance']) ? $row['balance'] : '',
			'tagged_amount' => isset($row['tagged_amount']) ? $row['tagged_amount'] : 0,
			'expense_id' => isset($row['expense_id']) ? $row['expense_id'] : null,
			'closing_id' => isset($row['closing_id']) ? $row['closing_id'] : null,
			'bank_transfer_id' => isset($row['bank_transfer_id']) ? $row['bank_transfer_id'] : null,
			'paypro_id' => isset($row['paypro_id']) ? $row['paypro_id'] : null,
			'salary_expense_ids' => isset($row['salary_expense_ids']) ? $row['salary_expense_ids'] : null,
			'statement_id' => isset($row['statement_id']) ? $row['statement_id'] : null,
			'is_council_fee' => isset($row['is_council_fee']) ? $row['is_council_fee'] : null,
			'profit_distribution_id' => isset($row['profit_distribution_id']) ? $row['profit_distribution_id'] : null,
			'loan_id' => isset($row['loan_id']) ? $row['loan_id'] : null,
			'reversal_payroll_id' => isset($row['reversal_payroll_id']) ? $row['reversal_payroll_id'] : null,
			'reversal_payroll_trans_id' => isset($row['reversal_payroll_trans_id']) ? $row['reversal_payroll_trans_id'] : null,
			'payment_relate_to' => $relate,
			'relate_type' => $relate['relate_type'],
			'relate_label' => $relate['relate_label'],
			'relate_detail' => $relate['relate_detail'],
			'is_tagged' => $is_tagged,
			'can_tag_debit_actions' => $can_tag_debit,
			'can_tag_credit_actions' => $can_tag_credit,
			'can_untag' => $is_tagged && !empty($relate['untag_type']),
			'untag_type' => $relate['untag_type'],
		);
	}

	private function _brs_parse_csv_lines($account_id, $filepath)
	{
		$account = $this->db->get_where('accounts', array('id'=>(int)$account_id))->row_array();
		$is_alhabib = $account && preg_match('/bank\s+al\s*habib\s+limited/i', $account['account_name']);
		if ($is_alhabib) {
			require_once APPPATH . 'libraries/Alhabib_statement_parser.php';
			$parser = new Alhabib_statement_parser();
			$parsed = $parser->parse($filepath);
			if ($parsed !== null) return $parsed;
			// All Al Habib accounts share the existing legacy Date / amount / Dr format.
			$account_id = 5;
		}
		$lines = array();
		$fh = @fopen($filepath, 'r');
		if (!$fh) return $lines;
		$row = 0;
		$account_id = (int)$account_id;
		while (($index = fgetcsv($fh)) !== false) {
			$row++;
			if (!is_array($index) || !count(array_filter($index, function ($v) { return $v !== null && $v !== ''; }))) {
				continue;
			}
			try {
				if ($account_id === 3) {
					if ($row == 14 && (!isset($index[0]) || $index[0] !== 'Transaction Date')) {
						fclose($fh);
						return array('error' => 'Wrong Csv Format.');
					}
					if ($row <= 14) continue;
					$newDate = date('Y-m-d', strtotime($index[0]));
					if ($newDate === date('Y-m-d') && date('Y-m-d', strtotime($index[0])) === date('Y-m-d')) {
						// allow same-day; legacy skipped when strtotime fails to today incorrectly — keep legacy skip when empty desc
					}
					if (!isset($index[2]) || $index[2] === '' || $index[2] === null) break;
					$parsed = date('Y-m-d', strtotime($index[0]));
					if (!$parsed || $parsed === '1970-01-01') continue;
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => $index[2],
						'debit' => str_replace('-', '', isset($index[3]) ? $index[3] : ''),
						'credit' => str_replace('-', '', isset($index[4]) ? $index[4] : ''),
						'balance' => isset($index[5]) ? $index[5] : '',
					);
				} elseif (in_array($account_id, array(5, 10, 12), true)) {
					if ($row == 4 && (!isset($index[0]) || $index[0] !== 'Date')) {
						fclose($fh);
						return array('error' => 'Wrong Csv Format.');
					}
					if ($row <= 4) continue;
					if (!isset($index[0]) || $index[0] === '') continue;
					$parsed = date('Y-m-d', strtotime($index[0]));
					if (!$parsed || $parsed === '1970-01-01') continue;
					$dr = (isset($index[5]) && $index[5] === 'Dr');
					$amt = str_replace('-', '', isset($index[4]) ? $index[4] : '');
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => isset($index[1]) ? $index[1] : '',
						'reference_no' => isset($index[2]) ? $index[2] : '',
						'debit' => $dr ? $amt : '',
						'credit' => $dr ? '' : $amt,
						'balance' => isset($index[7]) ? $index[7] : '',
					);
				} elseif ($account_id === 4) {
					if ($row == 4 && (!isset($index[0]) || $index[0] !== 'Date/Time')) {
						fclose($fh);
						return array('error' => 'Wrong Csv Format.');
					}
					if ($row <= 4) continue;
					if (!isset($index[0]) || $index[0] === '') continue;
					$dt = date_create_from_format('d/m/Y', $index[0]);
					if (!$dt) continue;
					$parsed = date_format($dt, 'Y-m-d');
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => trim((isset($index[2]) ? $index[2] : '') . ' ' . (isset($index[3]) ? $index[3] : '')),
						'reference_no' => isset($index[1]) ? $index[1] : '',
						'debit' => str_replace('-', '', isset($index[4]) ? $index[4] : ''),
						'credit' => str_replace('-', '', isset($index[5]) ? $index[5] : ''),
						'balance' => isset($index[6]) ? $index[6] : '',
					);
				} elseif (in_array($account_id, array(6, 11), true)) {
					if ($row == 1 && (!isset($index[0]) || $index[0] !== 'Date')) {
						fclose($fh);
						return array('error' => 'Wrong Csv Format.');
					}
					if ($row <= 2) continue;
					if (!isset($index[0]) || $index[0] === '') continue;
					$parsed = date('Y-m-d', strtotime($index[0]));
					if (!$parsed || $parsed === '1970-01-01') continue;
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => isset($index[1]) ? $index[1] : '',
						'debit' => str_replace('-', '', isset($index[2]) ? $index[2] : ''),
						'credit' => str_replace('-', '', isset($index[3]) ? $index[3] : ''),
						'balance' => isset($index[4]) ? $index[4] : '',
					);
				} elseif ($account_id === 7) {
					if ($row == 4 && (!isset($index[0]) || $index[0] !== 'Date/Time')) {
						fclose($fh);
						return array('error' => 'Wrong Csv Format.');
					}
					if ($row <= 4) continue;
					if (!isset($index[0]) || $index[0] === '') continue;
					$date = substr($index[0], 0, 10);
					$dt = date_create_from_format('d-m-Y', $date);
					if (!$dt) continue;
					$parsed = date_format($dt, 'Y-m-d');
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => isset($index[1]) ? $index[1] : '',
						'reference_no' => isset($index[2]) ? $index[2] : '',
						'debit' => str_replace('-', '', isset($index[5]) ? $index[5] : ''),
						'credit' => str_replace('-', '', isset($index[4]) ? $index[4] : ''),
						'balance' => '',
					);
				} else {
					// Generic: date, description, debit, credit, balance (skip header-ish first row)
					if ($row === 1 && isset($index[0]) && stripos((string)$index[0], 'date') !== false) continue;
					$parsed = date('Y-m-d', strtotime($index[0]));
					if (!$parsed || $parsed === '1970-01-01') continue;
					$lines[] = array(
						'trans_date' => $parsed,
						'description' => isset($index[1]) ? $index[1] : (isset($index[2]) ? $index[2] : ''),
						'debit' => isset($index[2]) ? str_replace(array(',', '-'), '', $index[2]) : '',
						'credit' => isset($index[3]) ? str_replace(array(',', '-'), '', $index[3]) : '',
						'balance' => isset($index[4]) ? $index[4] : '',
					);
				}
			} catch (Exception $e) {
				continue;
			}
		}
		fclose($fh);
		if ($is_alhabib && !count($lines)) return array('error'=>'No transactions found in Al Habib CSV.');
		return $lines;
	}

	public function recovery_review()
	{
		$this->_assert_section('__admin__');
		$this->load->model('Recovery_review','review');
		$from=$this->input->get('from');
		$to=$this->input->get('to');
		foreach (array($from,$to) as $day) {
			if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day) || $day<'2026-12-01' || $from>$to) {
				$this->_json(array('success'=>false,'message'=>'Invalid statement dates.'),422);
			}
		}
		$this->_json(array('success'=>true)+$this->review->review($from,$to,(string)$this->input->get('account_id')));
	}

	public function recovery_action()
	{
		$this->_assert_section('__admin__');
		if ($_SERVER['REQUEST_METHOD']!=='POST' || !$this->input->get_request_header('X-Pos-Token', TRUE)) {
			$this->_json(array('success'=>false,'message'=>'Authenticated POST required.'),403);
		}
		$this->load->model('Recovery_review','review');
		try {
			if (isset($_FILES['file'])) {
				$this->load->library('recovery_import');
				$lines=$this->recovery_import->read($_FILES['file']);
				$result=$this->recovery_import->run($this->db,$this->review,(int)$this->input->post('account_id'),$lines,$this->current_user,(string)$this->input->post('confirm'));
			} else {
				$this->review->change($this->_body(),$this->current_user);
				$result=array();
			}
			$this->_json(array('success'=>true)+$result);
		} catch (Exception $e) {
			$this->_json(array('success'=>false,'message'=>$e->getMessage()),422);
		}
	}

	public function master_fee_recovery()
	{
		$this->_assert_section('bank_reconciliation');
		$this->load->model('Master_fee_recovery', 'recovery');
		$q = $this->input->get();
		try {
			$data = $this->recovery->report($q, $this->_access_id_list('campus_ids'), $this->_access_id_list('allowed_bank_account_ids'));
		} catch (InvalidArgumentException $e) {
			$this->_json(array('success'=>false, 'message'=>$e->getMessage()), 422);
		}
		if (empty($q['detail'])) {
			$this->load->model('Recovery_review','review');
			$data['coverage']=$this->review->coverage($this->_access_id_list('allowed_bank_account_ids'));
			$data['banks'] = array();
			foreach ($this->_filter_by_ids($this->_bank_accounts_rows(), 'id', 'allowed_bank_account_ids') as $bank) {
				$data['banks'][] = array('id'=>$bank['id'], 'name'=>$bank['bank'], 'number'=>$bank['accountno'], 'label'=>$bank['label']);
			}
			$campuses = $this->db->select('campus_id,campus_name')->order_by('campus_name')->get('campuses')->result_array();
			$data['campuses'] = $this->_filter_by_ids($campuses, 'campus_id', 'campus_ids');
			$data['admin'] = $this->_is_admin();
			$data['courses'] = $this->db->select('course_id,course_name')->order_by('course_name')->get('courses')->result_array();
			$data['classes'] = $this->db->select('class_id,name,session,course_id')->order_by('name')->get('classes')->result_array();
			$data['actor'] = $this->_actor_name();
		}
		$this->_json(array('success'=>true) + $data);
	}

	/**
	 * GET bank_statement?from_date&to_date&account_id&tagged=0|1|
	 * Full legacy-shaped rows + accounts/campuses/categories for SPA tagging UI.
	 */
	public function bank_statement()
	{
		$this->_assert_section('bank_reconciliation');
		$from = $this->input->get('from_date');
		$to = $this->input->get('to_date');
		$account_id = $this->input->get('account_id');
		$tagged = $this->input->get('tagged');
		$page = (int)$this->input->get('page');
		$page_size = (int)$this->input->get('page_size');
		if ($page < 1) $page = 1;
		if ($page_size < 1) $page_size = 25;
		// Match the statement table's supported per-page options (up to 5000).
		if ($page_size > 5000) $page_size = 5000;
		if (!$from) $from = date('Y-m-01');
		if (!$to) $to = date('Y-m-d');
		$offset = ($page - 1) * $page_size;

		$meta = array(
			'accounts' => $this->_bank_accounts_rows(),
			'cash_accounts' => $this->_brs_cash_accounts(),
			'campuses' => $this->_brs_campuses(),
			'courses' => $this->db->select('course_id, course_name, campus_ids')->order_by('course_name')->get('courses')->result_array(),
			'departments' => $this->db->select('department_id, department_name')->order_by('department_name')->get('departments')->result_array(),
			'expense_categories' => $this->_brs_expense_categories(),
			'flags' => array(
				'is_admin' => $this->_is_admin(),
				'can_upload' => $this->_is_admin(),
			),
		);

		$pagination = array(
			'page' => $page,
			'page_size' => $page_size,
			'total' => 0,
			'total_pages' => 1,
		);

		if (!$this->_table_exists('bank_reconciliation_statement')) {
			$this->_json(array_merge(array(
				'success' => true,
				'from_date' => $from,
				'to_date' => $to,
				'entries' => array(),
				'pagination' => $pagination,
			), $meta));
		}

		list($fromSql, $params) = $this->_brs_statement_from_sql($from, $to, $account_id, $tagged);
		$countRow = $this->db->query('SELECT COUNT(*) AS cnt' . $fromSql, $params)->row_array();
		$total = (int)(isset($countRow['cnt']) ? $countRow['cnt'] : 0);
		$total_pages = $page_size > 0 ? max(1, (int)ceil($total / $page_size)) : 1;
		if ($page > $total_pages) {
			$page = $total_pages;
			$offset = ($page - 1) * $page_size;
		}
		$pagination = array(
			'page' => $page,
			'page_size' => $page_size,
			'total' => $total,
			'total_pages' => $total_pages,
		);

		$sql = "SELECT brs.*, brs.id AS trans_id, brs.statement_id AS str_id, brs.closing_id AS closing_bank_id,
					accounts.account_name, accounts.account_title"
			. $fromSql
			. ' ORDER BY brs.trans_date ASC, brs.id ASC LIMIT ' . (int)$page_size . ' OFFSET ' . (int)$offset;
		$raw = $this->db->query($sql, $params)->result_array();

		$entries = array();
		foreach ($raw as $row) {
			$entries[] = $this->_brs_enrich_entry($row);
		}

		$this->_json(array_merge(array(
			'success' => true,
			'from_date' => $from,
			'to_date' => $to,
			'account_id' => $account_id,
			'tagged' => $tagged,
			'entries' => $entries,
			'pagination' => $pagination,
		), $meta));
	}

	/**
	 * Legacy: Accounts::upload_bank_statement
	 * POST upload_bank_statement — multipart file+account_id OR JSON {account_id, lines:[...]}
	 */
	public function upload_bank_statement()
	{
		$this->_assert_section('bank_reconciliation');
		if (!$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'Admin only'), 403);
		}
		$body = $this->_body();
		$account_id = (int)(isset($body['account_id']) ? $body['account_id'] : $this->input->post('account_id'));
		if ($account_id <= 0) $this->_json(array('success' => false, 'message' => 'account_id required'), 400);

		$lines = array();
		$file_name = null;
		if (!empty($body['lines']) && is_array($body['lines'])) {
			$lines = $body['lines'];
		} elseif (!empty($_FILES['file']['tmp_name']) || !empty($_FILES['statement']['tmp_name'])) {
			$key = !empty($_FILES['file']['tmp_name']) ? 'file' : 'statement';
			$tmp = $_FILES[$key]['tmp_name'];
			$name = $_FILES[$key]['name'];
			$ext = pathinfo($name, PATHINFO_EXTENSION);
			$stored = 'stmt_' . date('YmdHis') . '_' . mt_rand(1000, 9999) . ($ext ? '.' . $ext : '');
			$parsed = $this->_brs_parse_csv_lines($account_id, $tmp);
			if (isset($parsed['error'])) {
				$this->_json(array('success' => false, 'message' => $parsed['error']), 400);
			}
			$this->load->library('s3_direct_storage');
			$mime = !empty($_FILES[$key]['type']) ? $_FILES[$key]['type'] : 'text/csv';
			$file_name = $this->s3_direct_storage->put_file($tmp, 'statements', $stored, $mime);
			if ($file_name === false) {
				$this->_json(array('success' => false, 'message' => 'Failed to store upload'), 500);
			}
			$lines = $parsed;
		} else {
			$this->_json(array('success' => false, 'message' => 'Provide lines[] JSON or CSV file'), 400);
		}

		$statement_no = null;
		if ($this->_table_exists('statement_upload_record')) {
			$this->db->insert('statement_upload_record', array(
				'date' => date('Y-m-d'),
				'account_id' => $account_id,
				'file' => $file_name ? $file_name : 'json_upload',
				'add_by' => $this->_actor_name(),
			));
			$statement_no = $this->db->insert_id();
		}

		$inserted = 0;
		foreach ($lines as $line) {
			$trans_date = isset($line['trans_date']) ? date('Y-m-d', strtotime($line['trans_date'])) : null;
			if (!$trans_date || $trans_date === '1970-01-01') continue;
			$row = array(
				'account_id' => $account_id,
				'trans_date' => $trans_date,
				'description' => isset($line['description']) ? $line['description'] : '',
				'debit' => isset($line['debit']) ? str_replace(',', '', (string)$line['debit']) : '',
				'credit' => isset($line['credit']) ? str_replace(',', '', (string)$line['credit']) : '',
				'balance' => isset($line['balance']) ? $line['balance'] : '',
			);
			if ($statement_no) $row['statement_no'] = $statement_no;
			if (!empty($line['reference_no'])) $row['reference_no'] = $line['reference_no'];
			$this->db->insert('bank_reconciliation_statement', $row);
			$inserted++;
		}
		$this->_json(array(
			'success' => true,
			'message' => "Uploaded $inserted lines",
			'statement_no' => $statement_no,
			'inserted' => $inserted,
		));
	}

	/**
	 * Legacy: Closing::tag_bank_trans + Accounts::tag_bank_trans (mutual / paypro / closing)
	 * POST tag_bank_trans — kept for conciliation + mutual compatibility
	 */
	public function tag_bank_trans()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$type = isset($body['type']) ? $body['type'] : 'closing';
		$tag_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : (isset($body['id']) ? $body['id'] : 0));

		if ($type === 'closing' || $type === 'closing_deposit') {
			$closing_id = (int)(isset($body['closing_id']) ? $body['closing_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
			if ($tag_id <= 0 || $closing_id <= 0) {
				$this->_json(array('success' => false, 'message' => 'tag_id and closing_id required'), 400);
			}
			$bank = $this->db->query('SELECT * FROM bank_reconciliation_statement WHERE id = ?', array($tag_id))->row_array();
			$closing = $this->db->query('SELECT * FROM closing_perday WHERE id = ?', array($closing_id))->row_array();
			if (!$bank || !$closing) $this->_json(array('success' => false, 'message' => 'Record not found'), 404);

			$credit = (int)str_replace(',', '', (string)$bank['credit']);
			$closed_amt = (int)str_replace(',', '', number_format((float)$closing['closed_amount']));
			if ($credit < $closed_amt && $this->_table_exists('expenses')) {
				$this->db->insert('expenses', array(
					'campus_id' => $closing['campus_id'],
					'expense_category_id' => 122,
					'title' => 'Expense against Closing ' . $closing['campus_closing_id'],
					'date' => date('Y-m-d'),
					'amount' => $closed_amt - $credit,
					'purpose' => 'Expense due to Cash short in Closing',
					'actual_date' => date('Y-m-d H:i:s'),
					'image' => '',
					'paid_type' => 'bank',
					'approved_status' => '1',
					'add_by_id' => (int)$this->current_user['user_id'],
					'add_by' => $this->_actor_name(),
				));
			}
			$this->db->where('id', $tag_id)->update('bank_reconciliation_statement', array('closing_id' => $closing_id));
			$this->db->where('id', $closing_id)->update('closing_perday', array(
				'checked_by' => '1',
				'created_at' => date('Y-m-d H:i:s'),
			));
			$this->_json(array('success' => true, 'message' => 'Closing deposit tagged'));
		}

		if ($type === 'bank_transfer' || $type === 'transfer' || $type === 'bank') {
			$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : (isset($body['related_id']) ? $body['related_id'] : 0));
			if ($tag_id <= 0 || $trans_id <= 0) {
				$this->_json(array('success' => false, 'message' => 'tag_id and bank_trans_id required'), 400);
			}
			$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('bank_transfer_id' => $tag_id));
			$this->db->where('id', $tag_id)->update('bank_reconciliation_statement', array('bank_transfer_id' => $trans_id));
			$this->_json(array('success' => true, 'message' => 'Bank transfer tagged'));
		}

        if ($type === 'paypro' || $type === 'pay_pro') {
            $this->load->library('paypro_reconciliation');
            $this->db->db_debug=false;
            try {
                $this->paypro_reconciliation->ensure_schema($this->db);
                $this->paypro_reconciliation->tag($this->db,
                    (int)(isset($body['bank_trans_id'])?$body['bank_trans_id']:@$body['id']),
                    (int)(isset($body['paypro_id'])?$body['paypro_id']:@$body['tag_id']),
                    isset($body['paid_via'])?$body['paid_via']:'',(int)$this->current_user['user_id']);
            } catch(Exception $e) { $this->_json(array('success'=>false,'message'=>$e->getMessage()),400); }
            $this->_json(array('success'=>true,'message'=>'PayPro tagged'));
        }

		$this->_json(array('success' => false, 'message' => 'Unknown type'), 400);
	}

	/**
	 * Legacy: Accounts::untag_bank_entry
	 * POST untag_bank_entry — {id}
	 */
	public function untag_bank_entry()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$id = (int)(isset($body['id']) ? $body['id'] : $this->input->get('id'));
		if ($id <= 0) $this->_json(array('success' => false, 'message' => 'id required'), 400);
		$row = $this->db->query('SELECT * FROM bank_reconciliation_statement WHERE id = ?', array($id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);

		if (!empty($row['bank_transfer_id'])) {
			$this->db->where('id', (int)$row['bank_transfer_id'])->update('bank_reconciliation_statement', array('bank_transfer_id' => null));
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('bank_transfer_id' => null));
		}
		if (!empty($row['closing_id'])) {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('closing_id' => null));
		}
		if (!empty($row['paypro_id'])) {
			$this->load->library('paypro_reconciliation');
			$this->paypro_reconciliation->ensure_schema($this->db);
			try { $this->paypro_reconciliation->untag($this->db,$id); }
			catch(Exception $e) { $this->_json(array('success'=>false,'message'=>$e->getMessage()),400); }
		}
		$this->_json(array('success' => true, 'message' => 'Successfully untagged'));
	}

	/**
	 * Unified untag — mirrors untag_payment / untag_bank_entry / untagentry / expense clears
	 * POST bank_untag — {statement_id, untag_type}
	 */
	public function bank_untag()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$id = (int)(isset($body['statement_id']) ? $body['statement_id'] : (isset($body['id']) ? $body['id'] : 0));
		$type = isset($body['untag_type']) ? $body['untag_type'] : 'auto';
		if ($id <= 0) $this->_json(array('success' => false, 'message' => 'statement_id required'), 400);
		$row = $this->db->query('SELECT * FROM bank_reconciliation_statement WHERE id = ?', array($id))->row_array();
		if (!$row) $this->_json(array('success' => false, 'message' => 'Not found'), 404);

		if ($type === 'auto') {
			$enriched = $this->_brs_enrich_entry($row);
			$type = $enriched['untag_type'] ? $enriched['untag_type'] : '';
		}

		if ($type === 'payment') {
			if ($this->_table_exists('payments')) {
				$this->db->where('statement_id', $id)->update('payments', array(
					'paid' => 0,
					'paid_date' => null,
					'tid_no' => null,
					'paid_challans' => null,
					'merged_challan' => null,
					'statement_id' => null,
				));
			}
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('statement_id' => null));
			$this->_json(array('success' => true, 'message' => 'Payment untagged'));
		}

		if ($type === 'bank') {
			if (!empty($row['bank_transfer_id'])) {
				$this->db->where('id', (int)$row['bank_transfer_id'])->where('bank_transfer_id', $id)->update('bank_reconciliation_statement', array('bank_transfer_id' => null));
			}
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('bank_transfer_id' => null));
			$this->_json(array('success' => true, 'message' => 'Bank transfer untagged'));
		}

		if ($type === 'entry') {
			if (empty($row['statement_id']) || !$this->_table_exists('transactions_history')) {
				$this->_json(array('success' => false, 'message' => 'No cash entry to untag'), 400);
			}
			$transaction = $this->db->query(
				'SELECT * FROM transactions_history WHERE id = ? LIMIT 1',
				array((int)$row['statement_id'])
			)->row_array();
			if (!$transaction) {
				$this->db->where('id', $id)->update('bank_reconciliation_statement', array('statement_id' => null));
				$this->_json(array('success' => true, 'message' => 'Cleared orphan statement link'));
			}
			$transaction_account_id = (int)$transaction['transaction_account_id'];
			$account = $this->db->query('SELECT * FROM accounts WHERE id = ? LIMIT 1', array($transaction_account_id))->row_array();
			$balance = $account ? (float)$account['amount'] : 0;
			$debit_amount = (int)str_replace(',', '', (string)$row['debit']);
			if ($debit_amount > 0 && $balance <= $debit_amount) {
				$this->_json(array('success' => false, 'message' => 'There is not enough amount in account.'), 400);
			}
			if ($debit_amount > 0) {
				$this->db->set('amount', "amount - {$debit_amount}", false);
				$this->db->where('id', $transaction_account_id);
				$this->db->update('accounts');
			} else {
				// cash deposit: credit entry — restore cash account
				$credit_amount = (int)str_replace(',', '', (string)$row['credit']);
				if ($credit_amount > 0) {
					$this->db->set('amount', 'amount + ' . $credit_amount, false);
					$this->db->where('id', $transaction_account_id);
					$this->db->update('accounts');
				}
			}
			$this->db->where('id', (int)$row['statement_id'])->delete('transactions_history');
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('statement_id' => null));
			$this->_json(array('success' => true, 'message' => 'Successfully untagged'));
		}

		if ($type === 'expense') {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('expense_id' => null));
			$this->_json(array('success' => true, 'message' => 'Expense untagged'));
		}

		if ($type === 'salary_expense') {
			if ($this->_table_exists('expenses')) {
				$this->db->where('bank_statement_id', $id)->update('expenses', array('bank_statement_id' => null));
			}
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('salary_expense_ids' => null));
			$this->_json(array('success' => true, 'message' => 'Salary expenses untagged'));
		}

        if ($type === 'paypro') {
            $this->load->library('paypro_reconciliation');
            $this->paypro_reconciliation->ensure_schema($this->db);
            $this->db->db_debug=false;
            try { $this->paypro_reconciliation->untag($this->db,$id); }
            catch(Exception $e) { $this->_json(array('success'=>false,'message'=>$e->getMessage()),400); }
            $this->_json(array('success'=>true,'message'=>'PayPro untagged'));
        }

		if ($type === 'closing') {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('closing_id' => null));
			$this->_json(array('success' => true, 'message' => 'Closing untagged'));
		}

		if ($type === 'council_fee') {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('is_council_fee' => null));
			$this->_json(array('success' => true, 'message' => 'Council fee flag cleared'));
		}

		if ($type === 'profit') {
			if (!empty($row['profit_distribution_id']) && $this->_table_exists('profit_distribution')) {
				$this->db->where('profit_distribution_id', (int)$row['profit_distribution_id'])->update('profit_distribution', array(
					'tagged' => 'no',
					'take_profit' => 0,
				));
			}
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('profit_distribution_id' => null));
			$this->_json(array('success' => true, 'message' => 'Profit untagged'));
		}

		if ($type === 'loan') {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array('loan_id' => null));
			$this->_json(array('success' => true, 'message' => 'Loan link cleared (loan record left intact)'));
		}

		if ($type === 'salary_reverse') {
			$this->db->where('id', $id)->update('bank_reconciliation_statement', array(
				'reversal_payroll_id' => null,
				'reversal_payroll_expense_id' => null,
				'reversal_payroll_trans_id' => null,
			));
			$this->_json(array('success' => true, 'message' => 'Salary reverse cleared'));
		}

		$this->_json(array('success' => false, 'message' => 'Unknown or unsupported untag_type: ' . $type), 400);
	}

	/**
	 * Legacy: Accounts::add_expense
	 * POST bank_add_expense — multipart or JSON
	 */
	public function bank_add_expense()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['trans_id']) ? $body['trans_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : $this->input->post('trans_id')));
		$campus_id = (int)(isset($body['ac_campus_id']) ? $body['ac_campus_id'] : (isset($body['campus_id']) ? $body['campus_id'] : $this->input->post('ac_campus_id')));
		$course_id = (int)(isset($body['course_id']) ? $body['course_id'] : $this->input->post('course_id'));
		$course = $this->db->get_where('courses', array('course_id' => $course_id))->row_array();
		$course_campuses = $course ? array_map('trim', explode(',', (string)$course['campus_ids'])) : array();
		if ($course_id > 0 && (!$course || !in_array((string)$campus_id, $course_campuses, true))) {
			$this->_json(array('success' => false, 'message' => 'Select a course offered at the selected campus'), 400);
		}
		$department_id = (int)(isset($body['department_id']) ? $body['department_id'] : $this->input->post('department_id'));
		if ($department_id > 0 && !$this->db->get_where('departments', array('department_id' => $department_id))->row_array()) $this->_json(array('success' => false, 'message' => 'Invalid department'), 400);
		$title = isset($body['title']) ? $body['title'] : $this->input->post('title');
		$purpose = isset($body['reason_disc']) ? $body['reason_disc'] : (isset($body['purpose']) ? $body['purpose'] : $this->input->post('reason_disc'));
		$amount = isset($body['amount']) ? $body['amount'] : $this->input->post('amount');

		$exp_cat = isset($body['expense_category_id']) ? $body['expense_category_id'] : $this->input->post('expense_category_id');
		if (is_array($exp_cat)) {
			$exp_cat = $exp_cat[count($exp_cat) - 1];
		}
		$exp_cat = (int)$exp_cat;

		if ($trans_id <= 0 || $campus_id <= 0 || $exp_cat <= 0 || $title === null || $title === '') {
			$this->_json(array('success' => false, 'message' => 'trans_id, campus, category, title required'), 400);
		}
		if (!$this->_table_exists('expenses')) {
			$this->_json(array('success' => false, 'message' => 'expenses table missing'), 500);
		}

		$brs = $this->db->query('SELECT * FROM bank_reconciliation_statement WHERE id = ?', array($trans_id))->row_array();
		if (!$brs) $this->_json(array('success' => false, 'message' => 'Statement row not found'), 404);
		if ($amount === null || $amount === '') {
			$amount = $this->_brs_num($brs['debit']);
		}

		$image = $this->_upload_proof();
		$this->db->insert('expenses', array(
			'campus_id' => $campus_id,
			'course_id' => $course_id ?: null,
			'department_id' => $department_id ?: null,
			'expense_category_id' => $exp_cat,
			'title' => $title,
			'date' => date('Y-m-d'),
			'amount' => $amount,
			'purpose' => $purpose,
			'paid_type' => 'bank',
			'actual_date' => date('Y-m-d H:i:s'),
			'image' => $image,
			'approved_status' => '1',
			'add_by_id' => (int)$this->current_user['user_id'],
			'add_by' => $this->_actor_name(),
		));
		$insert_id = (int)$this->db->insert_id();
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('expense_id' => $insert_id));

		$expense = $this->db->query(
			"SELECT expenses.*, expense_category.name AS category_name, campuses.campus_name
			 FROM expenses
			 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
			 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
			 WHERE expenses.expense_id = ? LIMIT 1",
			array($insert_id)
		)->row_array();

		$this->_json(array(
			'success' => true,
			'message' => 'Expense tagged',
			'expense_id' => $insert_id,
			'expense' => $expense,
		));
	}

	/** POST bank_find_mutual — {bank_trans_id, bank_id} */
	public function bank_find_mutual()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$bank_trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$bank_id = (int)(isset($body['bank_id']) ? $body['bank_id'] : (isset($body['account_id']) ? $body['account_id'] : 0));
		if ($bank_trans_id <= 0 || $bank_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id and bank_id required'), 400);
		}
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($bank_trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$debit = $this->_brs_num(isset($transaction['debit']) ? $transaction['debit'] : null);
		$credit = $this->_brs_num(isset($transaction['credit']) ? $transaction['credit'] : null);
		if ($debit <= 0 || $credit > 0) {
			$this->_json(array('success' => false, 'message' => 'Select a debit transaction to find its matching credit'), 400);
		}

		$entries = $this->db->query(
			"SELECT brs.*, brs.id AS tidx, accounts.account_name, accounts.account_title
			 FROM bank_reconciliation_statement brs
			 LEFT JOIN accounts ON accounts.id = brs.account_id
			 WHERE brs.trans_date = ? AND brs.account_id = ? AND brs.id <> ?
			 AND CAST(REPLACE(REPLACE(COALESCE(brs.credit, ''), ',', ''), ' ', '') AS DECIMAL(18,2)) = ?
			 AND CAST(REPLACE(REPLACE(COALESCE(brs.debit, ''), ',', ''), ' ', '') AS DECIMAL(18,2)) = 0
			 AND NOT " . $this->_brs_is_tagged_sql('brs') . "
			 GROUP BY brs.description, brs.id
			 ORDER BY brs.id ASC",
			array($transaction['trans_date'], $bank_id, $bank_trans_id, number_format($debit, 2, '.', ''))
		)->result_array();

		$out = array();
		foreach ($entries as $e) {
			$out[] = array(
				'id' => (int)$e['tidx'],
				'tidx' => (int)$e['tidx'],
				'trans_date' => $e['trans_date'],
				'description' => $e['description'],
				'debit' => $e['debit'],
				'credit' => $e['credit'],
				'balance' => $e['balance'],
				'account_name' => isset($e['account_name']) ? $e['account_name'] : '',
				'account_title' => isset($e['account_title']) ? $e['account_title'] : '',
			);
		}
		$this->_json(array('success' => true, 'entries' => $out));
	}

	/** POST bank_tag_mutual — {bank_trans_id, tag_id} */
	public function bank_tag_mutual()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$tag_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : 0);
		if ($trans_id <= 0 || $tag_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id and tag_id required'), 400);
		}
		if ($trans_id === $tag_id) $this->_json(array('success' => false, 'message' => 'Choose a different statement entry'), 400);
		$this->db->trans_begin();
		$locked = $this->db->query(
			'SELECT brs.*, ' . $this->_brs_is_tagged_sql('brs') . ' AS already_tagged FROM bank_reconciliation_statement brs WHERE brs.id IN (?, ?) ORDER BY brs.id FOR UPDATE',
			array($trans_id, $tag_id)
		)->result_array();
		$by_id = array();
		foreach ($locked as $row) $by_id[(int)$row['id']] = $row;
		$source = isset($by_id[$trans_id]) ? $by_id[$trans_id] : null;
		$target = isset($by_id[$tag_id]) ? $by_id[$tag_id] : null;
		if (!$source || !$target || !empty($source['already_tagged']) || !empty($target['already_tagged']) ||
			$this->_brs_num($source['debit']) <= 0 || $this->_brs_num($source['credit']) > 0 ||
			$this->_brs_num($target['credit']) <= 0 || $this->_brs_num($target['debit']) > 0 ||
			$source['trans_date'] !== $target['trans_date'] ||
			number_format($this->_brs_num($source['debit']), 2, '.', '') !== number_format($this->_brs_num($target['credit']), 2, '.', '')) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Select an untagged matching credit for the same date and amount'), 400);
		}
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('bank_transfer_id' => $tag_id));
		$this->db->where('id', $tag_id)->update('bank_reconciliation_statement', array('bank_transfer_id' => $trans_id));
		if (!$this->db->trans_status()) {
			$this->db->trans_rollback();
			$this->_json(array('success' => false, 'message' => 'Could not tag bank transfer'), 500);
		}
		$this->db->trans_commit();
		$other = $this->db->query(
			"SELECT brs.*, accounts.account_name FROM bank_reconciliation_statement brs
			 LEFT JOIN accounts ON accounts.id = brs.account_id WHERE brs.id = ?",
			array($tag_id)
		)->row_array();
		$this->_json(array('success' => true, 'message' => 'Bank transfer tagged', 'related' => $other));
	}

	/** POST bank_find_expenses — {bank_trans_id} */
	public function bank_find_expenses()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$bank_trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		if ($bank_trans_id <= 0) $this->_json(array('success' => false, 'message' => 'bank_trans_id required'), 400);
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($bank_trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (!$this->_table_exists('expenses')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$time = strtotime($transaction['trans_date']);
		$date = date('Y-m-01', $time);
		$enddate = date('Y-m-t', $time);
		$entries = $this->db->query(
			"SELECT expenses.*, expense_category.name AS category_name, campuses.campus_name
			 FROM expenses
			 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
			 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
			 WHERE paid_type = 'bank' AND date >= ? AND date <= ? AND bank_statement_id IS NULL
			 ORDER BY expenses.date ASC, expenses.expense_id ASC",
			array($date, $enddate)
		)->result_array();
		$this->_json(array(
			'success' => true,
			'statement_amount' => $this->_brs_num($transaction['debit']),
			'month_start' => $date,
			'month_end' => $enddate,
			'entries' => $entries,
		));
	}

	/** POST bank_tag_expenses — {bank_trans_id, expense_ids:[]|comma} */
	public function bank_tag_expenses()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$ids = isset($body['expense_ids']) ? $body['expense_ids'] : (isset($body['expense_user_ids']) ? $body['expense_user_ids'] : '');
		if (is_string($ids)) $ids = array_filter(array_map('intval', explode(',', $ids)));
		if (!is_array($ids)) $ids = array();
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if ($trans_id <= 0 || !count($ids)) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id and expense_ids required'), 400);
		}
		$this->db->where_in('expense_id', $ids)->update('expenses', array('bank_statement_id' => $trans_id));
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array(
			'salary_expense_ids' => implode(',', $ids),
		));
		$salary_expenses = $this->db->query(
			"SELECT expenses.*, expense_category.name AS category_name, campuses.campus_name
			 FROM expenses
			 LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
			 LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
			 WHERE bank_statement_id = ?",
			array($trans_id)
		)->result_array();
		$this->_json(array('success' => true, 'message' => 'Salary expenses tagged', 'expenses' => $salary_expenses));
	}

	/** POST bank_find_paypro — {bank_trans_id, from_date} */
    public function bank_find_paypro()
    {
        $this->_assert_section('bank_reconciliation');
        $body=$this->_body(); $channel=isset($body['paid_via']) ? $body['paid_via'] : '';
        $date=isset($body['from_date']) ? $body['from_date'] : '';
        $bank_id=(int)@$body['bank_trans_id'];
        $bank=$this->db->get_where('bank_reconciliation_statement',array('id'=>$bank_id))->row_array();
        if(!$bank) $this->_json(array('success'=>false,'message'=>'Bank transaction not found'),404);
        $this->load->library('paypro_reconciliation');
        $this->paypro_reconciliation->ensure_schema($this->db);
        $channel=$this->paypro_reconciliation->channel($channel);
        if(!in_array($channel,array('1Link','MBL','Debit/Credit'),true)) $this->_json(array('success'=>false,'message'=>'Select Paid Via'),400);
        $settlements=$this->db->get_where('pay_pro_settlement',array('settlement_date'=>$date))->result_array();
        $entries=array();
        foreach($settlements as $settlement) {
            $groups=$this->paypro_reconciliation->groups($this->db,(int)$settlement['id']);
            if(!isset($groups[$channel])) continue;
            $group=$groups[$channel];
            $entries[]=array_merge($settlement,$group,array('amount_matches'=>$this->paypro_reconciliation->amounts_match_for_tag($group['remaining'],$this->_brs_num($bank['credit']))));
        }
        $this->_json(array('success'=>true,'entries'=>$entries));
    }

    public function bank_tag_paypro()
    {
        $this->_assert_section('bank_reconciliation');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') $this->_json(array('success'=>false,'message'=>'POST required'),405);
        $body=$this->_body();
        $this->load->library('paypro_reconciliation');
        $this->paypro_reconciliation->ensure_schema($this->db);
        $this->db->db_debug=false;
        try {
            $this->paypro_reconciliation->tag($this->db,(int)@$body['bank_trans_id'],(int)@$body['tag_id'],(string)@$body['paid_via'],(int)$this->current_user['user_id']);
        } catch(Exception $e) { $this->_json(array('success'=>false,'message'=>$e->getMessage()),400); }
        $this->_json(array('success'=>true,'message'=>'PayPro channel tagged'));
    }

	/** POST bank_cash_withdrawal — legacy add_cash_in_hand */
	public function bank_cash_withdrawal()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['cash_trans_id']) ? $body['cash_trans_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
		$to = (int)(isset($body['cash_account_id']) ? $body['cash_account_id'] : 0);
		$accountamount = isset($body['amount']) ? (float)$body['amount'] : 0;
		$trasfer_reason = isset($body['reason_disc']) ? $body['reason_disc'] : (isset($body['reason']) ? $body['reason'] : '');
		if ($trans_id <= 0 || $to <= 0) {
			$this->_json(array('success' => false, 'message' => 'cash_trans_id and cash_account_id required'), 400);
		}
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if ($accountamount <= 0) $accountamount = $this->_brs_num($transaction['debit']);

		$image = $this->_upload_proof();
		$this->db->set('amount', 'amount + ' . $accountamount, false);
		$this->db->where('id', $to);
		$this->db->update('accounts');

		$this->db->insert('transactions_history', array(
			'from_account_id' => $transaction['account_id'],
			'to_account_id' => $to,
			'transaction_account_id' => $to,
			'amount' => $accountamount,
			'debit_credit' => 'D',
			'transaction_by' => $this->_actor_name(),
			'reason' => 'Funds Receive ' . $trasfer_reason,
			'proof_image' => $image,
			'created_at' => $transaction['trans_date'] . ' ' . date('H:i:s'),
		));
		$idf = (int)$this->db->insert_id();
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('statement_id' => $idf));
		$this->_json(array('success' => true, 'message' => 'Cash withdrawal tagged', 'history_id' => $idf));
	}

	/** POST bank_cash_deposit — legacy add_cash_deposit */
	public function bank_cash_deposit()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['cash_trans_id']) ? $body['cash_trans_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
		$cash_account_id = (int)(isset($body['cash_account_id']) ? $body['cash_account_id'] : 0);
		$reason = isset($body['reason_disc']) ? $body['reason_disc'] : (isset($body['reason']) ? $body['reason'] : '');
		$cash_deposit_amount = isset($body['cash_deposit_amount']) ? (float)$body['cash_deposit_amount'] : (isset($body['amount']) ? (float)$body['amount'] : 0);
		if ($trans_id <= 0 || $cash_account_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'cash_trans_id and cash_account_id required'), 400);
		}
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if ($cash_deposit_amount <= 0) $cash_deposit_amount = $this->_brs_num($transaction['credit']);

		$this->db->insert('transactions_history', array(
			'from_account_id' => $cash_account_id,
			'to_account_id' => $transaction['account_id'],
			'transaction_account_id' => $cash_account_id,
			'amount' => $cash_deposit_amount,
			'debit_credit' => 'C',
			'transaction_by' => $this->_actor_name(),
			'reason' => 'Funds Transfer ' . $reason,
			'proof_image' => '',
			'created_at' => $transaction['trans_date'] . ' ' . date('H:i:s'),
		));
		$idf = (int)$this->db->insert_id();
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('statement_id' => $idf));
		$this->db->set('amount', 'amount - ' . $cash_deposit_amount, false);
		$this->db->where('id', $cash_account_id);
		$this->db->update('accounts');
		$this->_json(array('success' => true, 'message' => 'Cash deposit tagged', 'history_id' => $idf));
	}

	/** POST bank_council_fee — {trans_id} */
	public function bank_council_fee()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['trans_id']) ? $body['trans_id'] : (isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0));
		if ($trans_id <= 0) $this->_json(array('success' => false, 'message' => 'trans_id required'), 400);
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('is_council_fee' => '1'));
		$this->_json(array('success' => true, 'message' => 'Selected as Council Fee Not Tagged'));
	}

	/** POST bank_find_profit — {bank_trans_id, amount?} */
	public function bank_find_profit()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$bank_trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		if ($bank_trans_id <= 0) $this->_json(array('success' => false, 'message' => 'bank_trans_id required'), 400);
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($bank_trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$amount = isset($body['amount']) ? (int)$body['amount'] : (int)$this->_brs_num($transaction['debit']);
		if (!$this->_table_exists('profit_distribution')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$entries = $this->db->query(
			"SELECT profit_distribution.*, campuses.campus_name, users.first_name, users.last_name
			 FROM profit_distribution
			 JOIN campuses ON campuses.campus_id = profit_distribution.campus_id
			 JOIN users ON users.user_id = profit_distribution.user_id
			 WHERE close_type = 'bank' AND tagged = 'no' AND CAST(amount AS SIGNED INTEGER) = ?
			 ORDER BY profit_distribution_id DESC",
			array($amount)
		)->result_array();
		$this->_json(array('success' => true, 'amount' => $amount, 'entries' => $entries));
	}

	/** POST bank_tag_profit — {bank_trans_id, tag_id} */
	public function bank_tag_profit()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$profit_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : (isset($body['profit_distribution_id']) ? $body['profit_distribution_id'] : 0));
		if ($trans_id <= 0 || $profit_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id and tag_id required'), 400);
		}
		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('profit_distribution_id' => $profit_id));
		$this->db->where('profit_distribution_id', $profit_id)->update('profit_distribution', array(
			'tagged' => 'yes',
			'take_profit' => 1,
		));
		$this->_json(array('success' => true, 'message' => 'Profit distribution tagged'));
	}

	/** POST bank_find_loan — {bank_trans_id, amount?} */
	public function bank_find_loan()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$bank_trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		if ($bank_trans_id <= 0) $this->_json(array('success' => false, 'message' => 'bank_trans_id required'), 400);
		$transaction = $this->db->query(
			'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
			array($bank_trans_id)
		)->row_array();
		if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		$amount = isset($body['amount']) ? (float)$body['amount'] : $this->_brs_num($transaction['debit']);
		if (!$this->_table_exists('loans')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$entries = $this->db->query(
			"SELECT users.first_name, users.last_name, users.cnic, loans.*
			 FROM loans
			 INNER JOIN users ON loans.user_id = users.user_id
			 WHERE loans.status = 1 AND cash_given IS NULL AND amount_approved = ?
			 ORDER BY loans.id DESC",
			array($amount)
		)->result_array();
		$this->_json(array('success' => true, 'amount' => $amount, 'entries' => $entries));
	}

	/** POST bank_tag_loan — {bank_trans_id, tag_id} — mirrors add_loan_deposit */
	public function bank_tag_loan()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$loan_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : (isset($body['loan_id']) ? $body['loan_id'] : 0));
		if ($trans_id <= 0 || $loan_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id and tag_id required'), 400);
		}
		$my_loan = $this->db->query('SELECT * FROM loans WHERE id = ? LIMIT 1', array($loan_id))->row_array();
		if (!$my_loan) $this->_json(array('success' => false, 'message' => 'Loan not found'), 404);
		$is_external_loan = $this->_field_exists('loans', 'is_external')
			&& (!empty($my_loan['is_external']) || ((int)(isset($my_loan['user_id']) ? $my_loan['user_id'] : 0) === 0 && trim((string)(isset($my_loan['borrower_name']) ? $my_loan['borrower_name'] : '')) !== ''));
		if ($is_external_loan && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'Only an admin can issue an external person loan'), 403);
		}

		$this->db->where('id', $trans_id)->update('bank_reconciliation_statement', array('loan_id' => $loan_id));

		$approve_amount = (float)$my_loan['amount_approved'];
		$months = (int)$my_loan['months_approved'];
		if ($months < 1) $months = 1;
		$amountavg = $approve_amount / $months;

		$this->db->where('id', $loan_id)->update('loans', array(
			'cash_given' => $approve_amount,
			'give_through' => 'bank',
			'cash_given_by' => 1,
		));

		$entry = $this->db->query(
			"SELECT users.*, loans.* FROM loans
			 JOIN users ON users.user_id = loans.user_id WHERE loans.id = ?",
			array($loan_id)
		)->row_array();

		$time = date('Y-m-d');
		for ($i = 1; $i <= $months; $i++) {
			if ($my_loan['type'] === 'ADVANCE') {
				$dead_line = $time;
			} else {
				$ts = strtotime(date('Y-m-d'));
				$dead_line = date('Y-m-30', strtotime("+{$i} month", $ts));
			}
			$this->db->insert('loan_plan', array(
				'amount' => $amountavg,
				'due_date' => $dead_line,
				'loan_id' => $loan_id,
				'created_by' => (int)$this->current_user['user_id'],
			));
		}

		if ($this->_table_exists('expenses')) {
			$cat = (isset($my_loan['type']) && $my_loan['type'] === 'ADVANCE') ? '30' : '31';
			$this->db->insert('expenses', array(
				'campus_id' => isset($entry['campus_id']) ? $entry['campus_id'] : null,
				'expense_category_id' => $cat,
				'title' => 'Advance / Loan',
				'date' => date('Y-m-d'),
				'amount' => $approve_amount,
				'purpose' => 'Advance / Loan Given to Employee',
				'user_id' => $my_loan['user_id'],
				'actual_date' => date('Y-m-d H:i:s'),
				'image' => '',
				'approved_status' => '1',
				'paid_type' => 'bank',
				'loan_id' => $loan_id,
				'add_by_id' => (int)$this->current_user['user_id'],
				'add_by' => $this->_actor_name(),
			));
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Loan tagged',
			'loan' => array(
				'id' => $loan_id,
				'name' => $entry ? trim($entry['first_name'] . ' ' . $entry['last_name']) : '',
				'amount' => $approve_amount,
				'months' => $months,
			),
		));
	}

	/** GET/POST bank_find_salaries?expense_id= — payrolls for a salary expense */
	public function bank_find_salaries()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$exp_id = (int)(isset($body['expense_id']) ? $body['expense_id'] : $this->input->get('expense_id'));
		if ($exp_id <= 0) $this->_json(array('success' => false, 'message' => 'expense_id required'), 400);
		if (!$this->_table_exists('payroll')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$entries = $this->db->query(
			"SELECT payroll.*, users.first_name, users.last_name
			 FROM payroll
			 LEFT JOIN users ON users.user_id = payroll.user_id
			 WHERE payroll.expense_id = ?
			 ORDER BY payroll.id DESC",
			array($exp_id)
		)->result_array();
		$this->_json(array('success' => true, 'entries' => $entries));
	}

	/**
	 * POST bank_find_salary_reverse
	 * Without payroll_id: list payrolls matching credit amount of bank_trans_id
	 * With payroll_id + from/to: find matching bank credits (legacy find_reverse_transactions)
	 */
	public function bank_find_salary_reverse()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$bank_trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$payroll_id = (int)(isset($body['payroll_id']) ? $body['payroll_id'] : (isset($body['tag_id']) ? $body['tag_id'] : 0));
		$from_date = isset($body['from_date']) ? $body['from_date'] : date('Y-m-01');
		$to_date = isset($body['to_date']) ? $body['to_date'] : date('Y-m-d');
		$expense_id = (int)(isset($body['expense_id']) ? $body['expense_id'] : 0);

		if ($expense_id > 0 && $payroll_id <= 0) {
			if (!$this->_table_exists('payroll')) {
				$this->_json(array('success' => true, 'mode' => 'payrolls', 'entries' => array()));
			}
			$entries = $this->db->query(
				"SELECT payroll.*, users.first_name, users.last_name
				 FROM payroll
				 LEFT JOIN users ON users.user_id = payroll.user_id
				 WHERE payroll.expense_id = ?
				 ORDER BY payroll.id DESC",
				array($expense_id)
			)->result_array();
			$this->_json(array('success' => true, 'mode' => 'payrolls', 'entries' => $entries));
		}

		if ($payroll_id <= 0) {
			if ($bank_trans_id <= 0) $this->_json(array('success' => false, 'message' => 'bank_trans_id or payroll_id required'), 400);
			$transaction = $this->db->query(
				'SELECT * FROM bank_reconciliation_statement WHERE id = ? LIMIT 1',
				array($bank_trans_id)
			)->row_array();
			if (!$transaction) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
			$amount = (int)$this->_brs_num($transaction['credit']);
			$entries = array();
			if ($this->_table_exists('payroll')) {
				$entries = $this->db->query(
					"SELECT payroll.*, users.first_name, users.last_name
					 FROM payroll
					 LEFT JOIN users ON users.user_id = payroll.user_id
					 WHERE CAST(earned_salary AS SIGNED) = ? AND expense_id IS NOT NULL
					 ORDER BY payroll.id DESC LIMIT 100",
					array($amount)
				)->result_array();
			}
			$this->_json(array('success' => true, 'mode' => 'payrolls', 'amount' => $amount, 'entries' => $entries));
		}

		$entry = $this->db->query('SELECT * FROM payroll WHERE id = ? LIMIT 1', array($payroll_id))->row_array();
		if (!$entry) $this->_json(array('success' => false, 'message' => 'Payroll not found'), 404);
		$salary = (int)$this->_brs_num($entry['earned_salary']);
		$entries = $this->db->query(
			"SELECT brs.*, brs.id AS tidx, accounts.account_name, accounts.account_title
			 FROM bank_reconciliation_statement brs
			 LEFT JOIN accounts ON accounts.id = brs.account_id
			 WHERE brs.trans_date >= ? AND brs.trans_date <= ?
			   AND CAST(REPLACE(credit, ',', '') AS SIGNED INTEGER) = ?
			 GROUP BY brs.description, brs.id
			 ORDER BY brs.trans_date ASC",
			array($from_date, $to_date, $salary)
		)->result_array();
		$out = array();
		foreach ($entries as $e) {
			$out[] = array(
				'id' => (int)$e['tidx'],
				'tidx' => (int)$e['tidx'],
				'account_name' => isset($e['account_name']) ? $e['account_name'] : '',
				'account_title' => isset($e['account_title']) ? $e['account_title'] : '',
				'trans_date' => $e['trans_date'],
				'description' => $e['description'],
				'debit' => $e['debit'],
				'credit' => $e['credit'],
				'balance' => $e['balance'],
				'payroll_id' => $payroll_id,
			);
		}
		$this->_json(array(
			'success' => true,
			'mode' => 'bank_entries',
			'payroll' => $entry,
			'entries' => $out,
		));
	}

	/** POST bank_tag_salary_reverse — {bank_trans_id, tag_id, payroll_id} */
	public function bank_tag_salary_reverse()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$trans_id = (int)(isset($body['bank_trans_id']) ? $body['bank_trans_id'] : 0);
		$tag_id = (int)(isset($body['tag_id']) ? $body['tag_id'] : 0);
		$payroll_id = (int)(isset($body['payroll_id']) ? $body['payroll_id'] : 0);
		if ($trans_id <= 0 || $tag_id <= 0 || $payroll_id <= 0) {
			$this->_json(array('success' => false, 'message' => 'bank_trans_id, tag_id, payroll_id required'), 400);
		}
		$entry = $this->db->query('SELECT * FROM payroll WHERE id = ? LIMIT 1', array($payroll_id))->row_array();
		if (!$entry) $this->_json(array('success' => false, 'message' => 'Payroll not found'), 404);

		$this->db->where('id', $tag_id)->update('bank_reconciliation_statement', array(
			'reversal_payroll_id' => $payroll_id,
			'reversal_payroll_expense_id' => $entry['expense_id'],
			'reversal_payroll_trans_id' => $trans_id,
		));
		$this->db->where('id', $payroll_id)->update('payroll', array(
			'expense_id' => null,
			'disburse_through' => 'pending',
		));
		$this->_json(array('success' => true, 'message' => 'Salary reverse tagged'));
	}

	/**
	 * Legacy: Excel_import::index
	 * GET paypro_settlements
	 */
	public function paypro_settlements()
	{
		$this->_assert_section('bank_reconciliation');
		if (!$this->_table_exists('pay_pro_settlement')) {
			$this->_json(array('success' => true, 'settlements' => array()));
		}
		$from = $this->input->get('from_date');
		$to = $this->input->get('to_date');
		$where = array();
		$params = array();
		if ($from) { $where[] = 'pay_pro_settlement.settlement_date >= ?'; $params[] = $from; }
		if ($to) { $where[] = 'pay_pro_settlement.settlement_date <= ?'; $params[] = $to; }
		$rows = $this->db->query(
			"SELECT pay_pro_settlement.*,
					CONCAT(users.first_name,' ',users.last_name) AS created_by_name
			 FROM pay_pro_settlement
			 LEFT JOIN users ON users.user_id = pay_pro_settlement.created_by"
			. ($where ? ' WHERE '.implode(' AND ', $where) : '')
			. ' ORDER BY pay_pro_settlement.settlement_date DESC, pay_pro_settlement.id DESC'
			. ($where ? '' : ' LIMIT 100'), $params
		)->result_array();
        $tags = array();
        $has_channels = $this->_table_exists('paypro_bank_channel_tags');
        if ($rows && $this->_table_exists('bank_reconciliation_statement')) {
            $this->db->select('b.paypro_id,b.credit,b.trans_date,b.description,a.account_title,a.account_name'.($has_channels ? ',t.paid_via' : ''))
                ->from('bank_reconciliation_statement b')->join('accounts a','a.id=b.account_id','left');
            if($has_channels) $this->db->join('paypro_bank_channel_tags t','t.bank_trans_id=b.id','left');
            $bank_rows = $this->db->where_in('b.paypro_id',array_column($rows,'id'))->get()->result_array();
            foreach ($bank_rows as $tag) $tags[(int)$tag['paypro_id']][] = $tag;
        }
        foreach ($rows as &$settlement) {
            $mbl=$this->db->select('SUM(received_amount) AS amount')->where('settlement_id',$settlement['id'])->where('UPPER(TRIM(paid_via)) =','MBL')->get('settlement_payments')->row_array();
            $settlement['mbl_amount']=(float)@$mbl['amount'];
            $settlement['deductions_amount'] = (float)$settlement['total_amount'] - (float)$settlement['paid_amount'];
            $settlement['bank_tags'] = isset($tags[(int)$settlement['id']]) ? $tags[(int)$settlement['id']] : array();
        }
		unset($settlement);
		$this->_json(array('success' => true, 'settlements' => $rows));
	}

	public function upload_paypro_settlement()
	{
		$this->_assert_section('bank_reconciliation');
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') $this->_json(array('success'=>false,'message'=>'POST required'),405);
		if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) $this->_json(array('success'=>false,'message'=>'Select a valid Excel file. Upload may exceed the server limit.'),400);
		$file = $_FILES['file'];
		if (!in_array(strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)),array('xls','xlsx'),true) || $file['size'] > 10*1024*1024 || !is_uploaded_file($file['tmp_name'])) {
			$this->_json(array('success'=>false,'message'=>'Select an .xls or .xlsx file up to 10 MB.'),400);
		}
		$this->load->library('PHPExcel',NULL,'excel');
		$this->load->library('paypro_settlement_import');
		try {
			if (strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)) === 'xlsx') {
				$parsed = $this->paypro_settlement_import->read_xlsx($file['tmp_name']);
			} else {
				$book = PHPExcel_IOFactory::load($file['tmp_name']);
				$parsed = $this->paypro_settlement_import->parse($book);
				$book->disconnectWorksheets();
			}
			// Return a JSON failure and let the importer roll back failed SQL.
			$this->db->db_debug = false;
			$this->load->library('paypro_reconciliation');
			$this->paypro_reconciliation->ensure_schema($this->db);
			$result = $this->paypro_settlement_import->save($this->db,$parsed,$this->current_user['user_id'], $this->input->post('preview') === '1', $this->paypro_reconciliation);
		} catch (Exception $e) {
			$this->_json(array('success'=>false,'message'=>$e->getMessage()),400);
		} catch (Throwable $e) {
			$this->_json(array('success'=>false,'message'=>'Unable to read this Excel file. Please check the settlement workbook.'),400);
		}
		$this->_json($result);
	}

	/**
	 * Legacy: Excel_import::entries
	 * GET paypro_settlement_entries?id=
	 */
	public function paypro_settlement_entries()
	{
		$this->_assert_section('bank_reconciliation');
		$id = (int)$this->input->get('id');
		if ($id <= 0) $this->_json(array('success' => false, 'message' => 'id required'), 400);
		if (!$this->_table_exists('settlement_payments')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$rows = $this->db->query(
			"SELECT settlement_payments.* FROM settlement_payments
			 WHERE settlement_id = ? ORDER BY id ASC",
			array($id)
		)->result_array();
		$tags = array();
		if ($this->_table_exists('bank_reconciliation_statement')) {
			$has_channels = $this->_table_exists('paypro_bank_channel_tags');
			$this->db->select('b.credit,b.trans_date,b.description,a.account_title,a.account_name'.($has_channels ? ',t.paid_via' : ''))
				->from('bank_reconciliation_statement b')->join('accounts a', 'a.id=b.account_id', 'left');
			if ($has_channels) $this->db->join('paypro_bank_channel_tags t', 't.bank_trans_id=b.id', 'left');
			$tags = $this->db->where('b.paypro_id', $id)->get()->result_array();
		}
		$this->load->library('paypro_reconciliation');
		foreach ($rows as &$row) {
			$row['bank_tags'] = array();
			foreach ($tags as $tag) {
				if (!empty($tag['paid_via']) && $this->paypro_reconciliation->channel($tag['paid_via']) === $this->paypro_reconciliation->channel($row['paid_via'])) $row['bank_tags'][] = $tag;
			}
			$row['legacy_bank_tag'] = count(array_filter($tags, function ($tag) { return empty($tag['paid_via']); })) > 0;
		}
		unset($row);
		$this->_json(array('success' => true, 'id' => $id, 'entries' => $rows));
	}

	/**
	 * Legacy: Excel_import::unpaid_entries
	 * GET paypro_untagged
	 */
	public function paypro_untagged()
	{
		$this->_assert_section('bank_reconciliation');
		if (!$this->_table_exists('students_payments')) {
			$this->_json(array('success' => true, 'entries' => array()));
		}
		$rows = $this->db->query(
			"SELECT students_payments.*, students.first_name, students.last_name, students.roll_no,
					campuses.campus_name, classes.name AS class_name
			 FROM students_payments
			 LEFT JOIN students ON students.student_id = students_payments.student_id
			 LEFT JOIN classes ON classes.class_id = students.class_id
			 LEFT JOIN campuses ON campuses.campus_id = classes.campus_id
			 WHERE students_payments.transaction_status = 'PAID'
			   AND students_payments.settlement_id IS NULL
			 ORDER BY students_payments.payment_id DESC
			 LIMIT 500"
		)->result_array();
		$this->_json(array('success' => true, 'entries' => $rows));
	}

	/**
	 * Legacy: Excel_import::manual_unpay
	 * POST paypro_manual_unpay — {payment_id}
	 */
	public function paypro_manual_unpay()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$payment_id = (int)(isset($body['payment_id']) ? $body['payment_id'] : 0);
		if ($payment_id <= 0) $this->_json(array('success' => false, 'message' => 'payment_id required'), 400);
		$this->db->where('payment_id', $payment_id)->update('students_payments', array('transaction_status' => 'UNPAID'));
		$this->_json(array('success' => true, 'message' => 'Payment marked UNPAID'));
	}

	/**
	 * Legacy: Excel_import::manual_pay
	 * POST paypro_manual_pay — {payment_id}
	 */
	public function paypro_manual_pay()
	{
		$this->_assert_section('bank_reconciliation');
		$body = $this->_body();
		$payment_id = (int)(isset($body['payment_id']) ? $body['payment_id'] : 0);
		if ($payment_id <= 0) $this->_json(array('success' => false, 'message' => 'payment_id required'), 400);
		$payment = $this->db->query(
			'SELECT * FROM students_payments WHERE payment_id = ? LIMIT 1',
			array($payment_id)
		)->row_array();
		if (!$payment) $this->_json(array('success' => false, 'message' => 'Not found'), 404);
		if (!empty($payment['challan_ids'])) {
			foreach (explode(',', $payment['challan_ids']) as $challan) {
				$challan = trim($challan);
				if ($challan === '') continue;
				$this->db->where('challan_no', $challan)->update('payments', array('paid' => 1));
			}
		}
		$this->db->where('payment_id', $payment_id)->update('students_payments', array(
			'transaction_status' => 'PAID',
			'updated_by' => $this->_actor_name(),
		));
		$this->_json(array('success' => true, 'message' => 'Payment marked PAID'));
	}

	/**
	 * Legacy: Excel_import::paypro_entries
	 * GET paypro_transactions?from_date&to_date=
	 */
	public function paypro_transactions()
	{
		$this->_assert_section('bank_reconciliation');
		$from = $this->input->get('from_date');
		$to = $this->input->get('to_date');
		if (!$from) $from = date('Y-m-d');
		if (!$to) $to = date('Y-m-d');
		if (!$this->_table_exists('students_payments')) {
			$this->_json(array('success' => true, 'from_date' => $from, 'to_date' => $to, 'transactions' => array()));
		}
		$rows = $this->db->query(
			"SELECT students_payments.*, students.first_name, students.last_name, students.roll_no
			 FROM students_payments
			 INNER JOIN students ON students.student_id = students_payments.student_id
			 WHERE students_payments.created_on >= ? AND students_payments.created_on <= ?
			 ORDER BY students_payments.payment_id DESC
			 LIMIT 1000",
			array($from, $to)
		)->result_array();
		$this->_json(array(
			'success' => true,
			'from_date' => $from,
			'to_date' => $to,
			'transactions' => $rows,
		));
	}

	/* ===================== Phase 4 — profit / misc / loans / bulk / howto ===================== */

	/**
	 * Legacy from-date for profit: last profit_distribution_date + 1 day (or 2000-01-01).
	 */
	private function _profit_from_date($campus_id)
	{
		$campus_id = (int)$campus_id;
		if (function_exists('getFromDateProfitDistribution')) {
			$from = getFromDateProfitDistribution($campus_id);
			if ($from) return $from;
		}
		if ($this->_table_exists('profit_distribution_date')) {
			$row = $this->db->query(
				'SELECT date FROM profit_distribution_date WHERE campus_id = ? ORDER BY date DESC LIMIT 1',
				array($campus_id)
			)->row_array();
			if ($row && !empty($row['date'])) {
				return date('Y-m-d', strtotime($row['date'] . ' +1 day'));
			}
		}
		return '2000-01-01';
	}

	/**
	 * Categories excluded from a profit-distribution pool.  The exclusions belong
	 * to the campus whose distribution is being calculated, not necessarily to
	 * every campus contributing expenses to its seat-share pool.
	 */
	private function _profit_special_expense_ids($rules_campus_id)
	{
		if (!$this->_table_exists('campus_partners')) return array();
		$cp = $this->db->query(
			'SELECT special_expense_ids FROM campus_partners WHERE campus_id = ? LIMIT 1',
			array((int)$rules_campus_id)
		)->row_array();
		if (!$cp || empty($cp['special_expense_ids'])) return array();
		$ids = json_decode($cp['special_expense_ids'], true);
		if (!is_array($ids)) return array();
		return array_values(array_unique(array_filter(array_map('intval', $ids))));
	}

	/** Safe wrapper matching legacy totalExpense (approved − special categories). */
	private function _profit_total_expense($campus_id, $from, $to, $rules_campus_id = null)
	{
		$campus_id = (int)$campus_id;
		$rules_campus_id = $rules_campus_id === null ? $campus_id : (int)$rules_campus_id;
		if (!$this->_table_exists('expenses')) return 0.0;
		$dateCol = $this->_field_exists('expenses', 'actual_date') ? 'actual_date' : 'date';
		$row = $this->db->query(
			"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
			 WHERE campus_id = ? AND {$dateCol} >= ? AND {$dateCol} <= ?
			   AND (approved_status = '1' OR approved_status = 1)",
			array($campus_id, $from, $to)
		)->row_array();
		$total = (float)(isset($row['amount']) ? $row['amount'] : 0);

		$ids = $this->_profit_special_expense_ids($rules_campus_id);
		if (count($ids)) {
			$in = implode(',', $ids);
			$spec = $this->db->query(
				"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
				 WHERE campus_id = ? AND {$dateCol} >= ? AND {$dateCol} <= ?
				   AND (approved_status = '1' OR approved_status = 1)
				   AND expense_category_id IN ({$in})",
				array($campus_id, $from, $to)
			)->row_array();
			$total -= (float)(isset($spec['amount']) ? $spec['amount'] : 0);
		}
		return $total;
	}

	private function _profit_special_expense($campus_id, $from, $to)
	{
		$campus_id = (int)$campus_id;
		if (!$this->_table_exists('expenses') || !$this->_table_exists('campus_partners')) return 0.0;
		$cp = $this->db->query(
			'SELECT special_expense_ids FROM campus_partners WHERE campus_id = ? LIMIT 1',
			array($campus_id)
		)->row_array();
		if (!$cp || empty($cp['special_expense_ids'])) return 0.0;
		$ids = json_decode($cp['special_expense_ids'], true);
		if (!is_array($ids) || !count($ids)) return 0.0;
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if (!count($ids)) return 0.0;
		$dateCol = $this->_field_exists('expenses', 'actual_date') ? 'actual_date' : 'date';
		$in = implode(',', $ids);
		$row = $this->db->query(
			"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
			 WHERE campus_id = ? AND {$dateCol} >= ? AND {$dateCol} <= ?
			   AND (approved_status = '1' OR approved_status = 1)
			   AND expense_category_id IN ({$in})",
			array($campus_id, $from, $to)
		)->row_array();
		return (float)(isset($row['amount']) ? $row['amount'] : 0);
	}

	/** Prefer legacy totalRecovery + contractors (merged challan rules). */
	private function _profit_total_recovery($campus_id, $from, $to)
	{
		$recovery = 0.0;
		if (function_exists('totalRecovery')) {
			try {
				$recovery += (float)totalRecovery($campus_id, $from, $to);
			} catch (Exception $e) {
				$recovery = 0.0;
			}
		} else {
			$campus_id = (int)$campus_id;
			if ($this->_table_exists('payments') && $this->_table_exists('students') && $this->_table_exists('classes')) {
				$row = $this->db->query(
					"SELECT COALESCE(SUM(CASE WHEN payments.actual_amount > 0 THEN payments.actual_amount ELSE payments.amount END),0) AS amount
					 FROM payments
					 INNER JOIN students ON students.student_id = payments.student_id
					 INNER JOIN classes ON classes.class_id = students.class_id
					 WHERE classes.campus_id = ?
					   AND payments.actual_paid_date >= ? AND payments.actual_paid_date <= ?
					   AND payments.paid = 1 AND payments.contract_id = 0",
					array($campus_id, $from, $to)
				)->row_array();
				$recovery = (float)(isset($row['amount']) ? $row['amount'] : 0);
			}
		}
		if (function_exists('totalRecoveryContractors')) {
			try {
				$recovery += (float)totalRecoveryContractors($campus_id, $from, $to);
			} catch (Exception $e) { /* ignore */ }
		}
		return $recovery;
	}

	private function _profit_not_approved($campus_id, $from, $to)
	{
		if (function_exists('getNotApprovedExpenses')) {
			try {
				return (float)getNotApprovedExpenses($campus_id, $from, $to);
			} catch (Exception $e) { /* fall through */ }
		}
		if (!$this->_table_exists('expenses')) return 0.0;
		$dateCol = $this->_field_exists('expenses', 'actual_date') ? 'actual_date' : 'date';
		$row = $this->db->query(
			"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
			 WHERE campus_id = ? AND {$dateCol} >= ? AND {$dateCol} <= ?
			   AND (approved_status = '0' OR approved_status = 0)",
			array((int)$campus_id, $from, $to)
		)->row_array();
		return (float)(isset($row['amount']) ? $row['amount'] : 0);
	}

	private function _profit_shift_deduction($campus_id)
	{
		if (!$this->_table_exists('student_shift_details')) return 0.0;
		$row = $this->db->query(
			"SELECT COALESCE(SUM(expense_amount),0) AS amount
			 FROM student_shift_details WHERE from_class = ? AND status = '0'",
			array((int)$campus_id)
		)->row_array();
		return (float)(isset($row['amount']) ? $row['amount'] : 0);
	}

	private function _profit_shift_earning($campus_id)
	{
		if (!$this->_table_exists('student_shift_details')) return 0.0;
		$row = $this->db->query(
			"SELECT COALESCE(SUM(earned_amount),0) AS amount
			 FROM student_shift_details WHERE to_class = ? AND received_status = '0'",
			array((int)$campus_id)
		)->row_array();
		return (float)(isset($row['amount']) ? $row['amount'] : 0);
	}

	/**
	 * Seat-shared expense pool (legacy index / campus_profit loop).
	 * Returns expense_lines, pool_expense, divided_expense, seats, my_seats, share_campus_ids.
	 */
	private function _profit_seat_expense($campus_id, $from, $to)
	{
		$campus_id = (int)$campus_id;
		$lines = array();
		$pool = 0.0;
		$seats = 0.0;
		$my_seats = 0.0;
		$share_ids = array();

		$partner = null;
		if ($this->_table_exists('campus_partners')) {
			$partner = $this->db->query(
				'SELECT * FROM campus_partners WHERE campus_id = ? LIMIT 1',
				array($campus_id)
			)->row_array();
		}
		$port_campuses = ($partner && !empty($partner['campus_share_ids']))
			? json_decode($partner['campus_share_ids'], true) : null;
		$port_seats = ($partner && !empty($partner['no_of_seats']))
			? json_decode($partner['no_of_seats'], true) : null;

		if (is_array($port_campuses) && count($port_campuses)) {
			foreach ($port_campuses as $i => $port_campus) {
				$port_campus = (int)$port_campus;
				$seat = is_array($port_seats) && isset($port_seats[$i]) ? (float)$port_seats[$i] : 0;
				if ($port_campus === $campus_id) $my_seats = $seat;
				$seats += $seat;
				$share_ids[] = $port_campus;
				$exp = $this->_profit_total_expense($port_campus, $from, $to, $campus_id);
				$pool += $exp;
				$c = $this->db->query(
					'SELECT campus_name, campus_code FROM campuses WHERE campus_id = ? LIMIT 1',
					array($port_campus)
				)->row_array();
				$lines[] = array(
					'campus_id' => $port_campus,
					'campus_name' => $c ? $c['campus_name'] : ('Campus #' . $port_campus),
					'campus_code' => $c && isset($c['campus_code']) ? $c['campus_code'] : '',
					'roll_no_code' => $c && isset($c['campus_code']) ? $c['campus_code'] : '',
					'seats' => $seat,
					'expense' => $exp,
				);
			}
		} else {
			// No partners row — treat this campus alone
			$exp = $this->_profit_total_expense($campus_id, $from, $to, $campus_id);
			$pool = $exp;
			$my_seats = 1;
			$seats = 1;
			$share_ids[] = $campus_id;
			$c = $this->db->query(
				'SELECT campus_name, campus_code FROM campuses WHERE campus_id = ? LIMIT 1',
				array($campus_id)
			)->row_array();
			$lines[] = array(
				'campus_id' => $campus_id,
				'campus_name' => $c ? $c['campus_name'] : ('Campus #' . $campus_id),
				'campus_code' => $c && isset($c['campus_code']) ? $c['campus_code'] : '',
				'roll_no_code' => $c && isset($c['campus_code']) ? $c['campus_code'] : '',
				'seats' => 1,
				'expense' => $exp,
			);
		}

		$divided = 0.0;
		if ($my_seats > 0 && $seats > 0) {
			$divided = ($pool / $seats) * $my_seats;
		}
		$divided = round($divided, 2);

		return array(
			'expense_lines' => $lines,
			'pool_expense' => round($pool, 2),
			'divided_expense' => $divided,
			'seats' => $seats,
			'my_seats' => $my_seats,
			'share_campus_ids' => $share_ids,
		);
	}

	private function _profit_partners_list($campus_id, $net_profit)
	{
		$partners = array();
		if (!$this->_table_exists('campus_partners')) return $partners;
		$cp = $this->db->query(
			'SELECT partners FROM campus_partners WHERE campus_id = ? LIMIT 1',
			array((int)$campus_id)
		)->row_array();
		$raw = ($cp && !empty($cp['partners'])) ? json_decode($cp['partners'], true) : null;
		if (!is_array($raw)) return $partners;
		for ($i = 0; $i + 1 < count($raw); $i += 2) {
			$user_id = (int)$raw[$i];
			$pct = (float)$raw[$i + 1];
			if ($user_id <= 0) continue;
			$u = $this->db->query(
				'SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1',
				array($user_id)
			)->row_array();
			$partners[] = array(
				'user_id' => $user_id,
				'name' => $u ? trim($u['first_name'] . ' ' . $u['last_name']) : ('User #' . $user_id),
				'percentage' => $pct,
				'amount' => round(($pct / 100.0) * $net_profit, 2),
			);
		}
		return $partners;
	}

	private function _profit_partners_labels($campus_id)
	{
		$list = $this->_profit_partners_list($campus_id, 0);
		if (!count($list)) return 'N/A';
		$bits = array();
		foreach ($list as $p) {
			$bits[] = $p['name'] . ' = ' . $p['percentage'] . ' %';
		}
		return implode("\n", $bits);
	}

	/**
	 * Legacy Accounts::index — per campus last-closed+1 → today, seat-divided expense.
	 * GET profit_campuses
	 */
	public function profit_campuses()
	{
		$this->_assert_section('profit_distribution');
		// Keep the summary aligned with campus_profit, which follows the legacy
		// closing rule and only calculates through yesterday.
		$to = date('Y-m-d', strtotime('-1 day'));
		$sql = 'SELECT campus_id, campus_name, campus_code FROM campuses';
		if ($this->_field_exists('campuses', 'status')) {
			$sql .= ' WHERE status = 1';
		}
		$sql .= ' ORDER BY campus_name ASC';
		$campuses = $this->db->query($sql)->result_array();
		$out = array();
		foreach ($campuses as $c) {
			$cid = (int)$c['campus_id'];
			$from = $this->_profit_from_date($cid);
			$seat = $this->_profit_seat_expense($cid, $from, $to);
			$expense_share = (float)$seat['divided_expense'];
			$special = $this->_profit_special_expense($cid, $from, $to);
			$shift_deduction = $this->_profit_shift_deduction($cid);
			$expense = $expense_share + $special + $shift_deduction;
			$regular_recovery = $this->_profit_total_recovery($cid, $from, $to);
			$shift_earning = $this->_profit_shift_earning($cid);
			$recovery = $regular_recovery + $shift_earning;
			$net = $recovery - $expense;
			$out[] = array(
				'campus_id' => $cid,
				'campus_name' => $c['campus_name'],
				'campus_code' => isset($c['campus_code']) ? $c['campus_code'] : '',
				'from' => $from,
				'from_label' => ($from === '2000-01-01') ? 'Start' : $from,
				'to' => $to,
				'expense_lines' => $seat['expense_lines'],
				'pool_expense' => $seat['pool_expense'],
				'divided_expense' => $expense_share,
				'special_expense' => $special,
				'shift_deduction' => $shift_deduction,
				'total_expense' => round($expense, 2),
				'regular_recovery' => round($regular_recovery, 2),
				'shift_earning' => $shift_earning,
				'total_recovery' => round($recovery, 2),
				'net_profit' => round($net, 2),
				'partners_label' => $this->_profit_partners_labels($cid),
				'partners' => $this->_profit_partners_list($cid, $net),
			);
		}
		$this->_json(array('success' => true, 'to' => $to, 'campuses' => $out));
	}

	/**
	 * Legacy Accounts::campus_profit — full breakdown tiles + history + distribute meta.
	 * GET campus_profit?campus_id&till_date=&search_from=&search_to=
	 */
	public function campus_profit()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		if ($campus_id <= 0) $this->_json(array('success' => false, 'message' => 'campus_id required'), 400);

		$yesterday = date('Y-m-d', strtotime('-1 day'));
		$till = $this->input->get('till_date');
		if (!$till) $till = $this->input->get('to');
		if (!$till) $till = $this->input->get('to_date');
		if (!$till) $till = $yesterday;
		// Legacy datepicker end = -1d
		if ($till > $yesterday) $till = $yesterday;

		$from = $this->_profit_from_date($campus_id);
		$campus = $this->db->query(
			'SELECT campus_id, campus_name, campus_code FROM campuses WHERE campus_id = ? LIMIT 1',
			array($campus_id)
		)->row_array();

		$seat = $this->_profit_seat_expense($campus_id, $from, $till);
		$expense_share = (float)$seat['divided_expense'];
		$special = $this->_profit_special_expense($campus_id, $from, $till);
		$shift_deduct = $this->_profit_shift_deduction($campus_id);
		$total_expense = $shift_deduct + $expense_share + $special;

		$regular_recovery = $this->_profit_total_recovery($campus_id, $from, $till);
		$shift_earn = $this->_profit_shift_earning($campus_id);
		$total_recovery = $regular_recovery + $shift_earn;
		$net = $total_recovery - $total_expense;

		$not_approved = 0.0;
		foreach ($seat['share_campus_ids'] as $sid) {
			$not_approved += $this->_profit_not_approved((int)$sid, $from, $till);
		}
		$not_approved_self = $this->_profit_not_approved($campus_id, $from, $till);

		$partners = $this->_profit_partners_list($campus_id, $net);

		// Islamabad special badges (campus_id == 7) — structured for SPA
		$islamabad = null;
		if ($campus_id === 7) {
			$first = $this->db->query(
				"SELECT COALESCE(SUM(payments.actual_amount),0) AS amount
				 FROM payments
				 INNER JOIN students ON students.student_id = payments.student_id
				 INNER JOIN classes ON classes.class_id = students.class_id
				 WHERE classes.campus_id = ? AND classes.class_id = 11
				   AND payments.actual_paid_date >= ? AND payments.actual_paid_date <= ?
				   AND payments.paid = 1",
				array($campus_id, $from, $till)
			)->row_array();
			$first_amt = (float)(isset($first['amount']) ? $first['amount'] : 0);
			$rest = $this->db->query(
				"SELECT COALESCE(SUM(payments.actual_amount),0) AS amount
				 FROM payments
				 INNER JOIN students ON students.student_id = payments.student_id
				 INNER JOIN classes ON classes.class_id = students.class_id
				 WHERE classes.campus_id = ? AND classes.class_id != 11
				   AND payments.actual_paid_date >= ? AND payments.actual_paid_date <= ?
				   AND payments.paid = 1",
				array($campus_id, $from, $till)
			)->row_array();
			$rest_amt = (float)(isset($rest['amount']) ? $rest['amount'] : 0);
			$expAll = $this->db->query(
				"SELECT COALESCE(SUM(amount),0) AS amount FROM expenses
				 WHERE campus_id = ? AND date >= ? AND date <= ?",
				array($campus_id, $from, $till)
			)->row_array();
			$expAmt = (float)(isset($expAll['amount']) ? $expAll['amount'] : 0);
			$second_net = $rest_amt - $expAmt;
			$u1 = $this->db->query("SELECT first_name, last_name FROM users WHERE user_id = 1 LIMIT 1")->row_array();
			$u29 = $this->db->query("SELECT first_name, last_name FROM users WHERE user_id = 29 LIMIT 1")->row_array();
			$islamabad = array(
				'first_badge_amount' => $first_amt,
				'first_badge_partners' => array(
					array(
						'user_id' => 1,
						'name' => $u1 ? trim($u1['first_name'] . ' ' . $u1['last_name']) : 'User #1',
						'percentage' => 50,
						'amount' => round(0.5 * $first_amt, 2),
					),
					array(
						'user_id' => 29,
						'name' => $u29 ? trim($u29['first_name'] . ' ' . $u29['last_name']) : 'User #29',
						'percentage' => 50,
						'amount' => round(0.5 * $first_amt, 2),
					),
				),
				'second_badge_net' => $second_net,
				'second_badge_partners' => $this->_profit_partners_list($campus_id, $second_net),
			);
		}

		// History — default last 3 closes; optional search_from / search_to
		$search_from = $this->input->get('search_from');
		if (!$search_from) $search_from = $this->input->get('search_from_date');
		$search_to = $this->input->get('search_to');
		if (!$search_to) $search_to = $this->input->get('search_to_date');
		$distributions = array();
		$history_mode = 'recent';
		if ($this->_table_exists('profit_distribution')) {
			$dates = array();
			if ($search_from && $search_to && $this->_table_exists('profit_distribution_date')) {
				$history_mode = 'search';
				$dateRows = $this->db->query(
					"SELECT date FROM profit_distribution_date
					 WHERE campus_id = ? AND date >= ? AND date <= ?
					 ORDER BY date DESC",
					array($campus_id, $search_from, $search_to)
				)->result_array();
				foreach ($dateRows as $dr) $dates[] = $dr['date'];
			} elseif ($this->_table_exists('profit_distribution_date')) {
				$dateRows = $this->db->query(
					"SELECT date FROM profit_distribution_date
					 WHERE campus_id = ? ORDER BY date DESC LIMIT 3",
					array($campus_id)
				)->result_array();
				foreach ($dateRows as $dr) $dates[] = $dr['date'];
			}
			if (count($dates)) {
				$placeholders = implode(',', array_fill(0, count($dates), '?'));
				$params = array_merge(array($campus_id), $dates);
				$distributions = $this->db->query(
					"SELECT profit_distribution.*,
							users.first_name, users.last_name,
							CONCAT(COALESCE(users.first_name,''),' ',COALESCE(users.last_name,'')) AS partner_name
					 FROM profit_distribution
					 INNER JOIN users ON users.user_id = profit_distribution.user_id
					 WHERE profit_distribution.campus_id = ?
					   AND profit_distribution.to_date IN ($placeholders)
					 ORDER BY profit_distribution.to_date DESC",
					$params
				)->result_array();
				foreach ($distributions as &$d) {
					$img = isset($d['record']) ? $d['record'] : '';
					$d['image_url'] = $img ? $this->_upload_url($img) : null;
					if (!isset($d['id']) && isset($d['profit_distribution_id'])) {
						$d['id'] = (int)$d['profit_distribution_id'];
					}
				}
				unset($d);
			}
		}

		$can_distribute = ($net > 0) && ($not_approved_self <= 0) && count($partners) > 0;

		$this->_json(array(
			'success' => true,
			'campus_id' => $campus_id,
			'campus_name' => $campus ? $campus['campus_name'] : '',
			'campus_code' => $campus && isset($campus['campus_code']) ? $campus['campus_code'] : '',
			'from' => $from,
			'from_label' => ($from === '2000-01-01') ? 'Start' : $from,
			'to' => $till,
			'till_date' => $till,
			'till_max' => $yesterday,
			'expense_lines' => $seat['expense_lines'],
			'pool_expense' => $seat['pool_expense'],
			'expense_share' => $expense_share,
			'special_expense' => $special,
			'shift_deduction' => $shift_deduct,
			'total_expense' => round($total_expense, 2),
			'regular_recovery' => round($regular_recovery, 2),
			'shift_earning' => $shift_earn,
			'total_recovery' => round($total_recovery, 2),
			'net_profit' => round($net, 2),
			'not_approved_expenses' => round($not_approved, 2),
			'not_approved_self' => round($not_approved_self, 2),
			'partners_label' => $this->_profit_partners_labels($campus_id),
			'partners' => $partners,
			'islamabad' => $islamabad,
			'can_distribute' => $can_distribute,
			'block_reason' => $net <= 0
				? "Can't close due to Remaining Balance"
				: ($not_approved_self > 0
					? 'Kindly approve pending expenses to proceed Campus Profit Distribution'
					: (count($partners) ? null : 'No campus partners configured')),
			'history_mode' => $history_mode,
			'search_from' => $search_from ?: date('Y-m-d'),
			'search_to' => $search_to ?: date('Y-m-d'),
			'distributions' => is_array($distributions) ? $distributions : array(),
		));
	}

	/** Campus IDs in seat-share pool for this campus (legacy campus_share_ids). */
	private function _profit_share_campus_ids($campus_id)
	{
		$campus_id = (int)$campus_id;
		$ids = array($campus_id);
		if (!$this->_table_exists('campus_partners')) return $ids;
		$partner = $this->db->query(
			'SELECT campus_share_ids FROM campus_partners WHERE campus_id = ? LIMIT 1',
			array($campus_id)
		)->row_array();
		if ($partner && !empty($partner['campus_share_ids'])) {
			$decoded = json_decode($partner['campus_share_ids'], true);
			if (is_array($decoded) && count($decoded)) {
				$ids = array_values(array_unique(array_map('intval', $decoded)));
			}
		}
		return $ids;
	}

	/**
	 * Legacy Accounts::total_expenses — approved expenses excluding special cats across share campuses.
	 * GET profit_total_expenses?campus_id&from&to
	 */
	public function profit_total_expenses()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		$from = $this->input->get('from');
		if (!$from) $from = $this->input->get('from_date');
		$to = $this->input->get('to');
		if (!$to) $to = $this->input->get('to_date');
		if ($campus_id <= 0 || !$from || !$to) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from, to required'), 400);
		}
		$rows = array();
		foreach ($this->_profit_share_campus_ids($campus_id) as $cid) {
			$part = $this->_profit_total_expense_rows((int)$cid, $from, $to, $campus_id);
			if (is_array($part) && count($part)) {
				$rows = array_merge($rows, $part);
			}
		}
		$this->_json(array('success' => true, 'rows' => $rows, 'from' => $from, 'to' => $to));
	}

	/**
	 * Approved expenses for profit total drill-down (excludes special categories).
	 */
	private function _profit_total_expense_rows($campus_id, $from, $to, $rules_campus_id = null)
	{
		if (!$this->_table_exists('expenses')) return array();

		$special_ids = $this->_profit_special_expense_ids(
			$rules_campus_id === null ? $campus_id : $rules_campus_id
		);

		$this->db->select(
			'expenses.*, campuses.campus_name, expense_category.name AS category_name, expense_category.name AS name',
			false
		);
		$this->db->from('expenses');
		$this->db->join('campuses', 'campuses.campus_id = expenses.campus_id', 'inner');
		$this->db->join(
			'expense_category',
			'expense_category.expense_category_id = expenses.expense_category_id',
			'left'
		);
		$this->db->where('expenses.campus_id', (int)$campus_id);
		$this->db->where('expenses.actual_date >=', $from);
		$this->db->where('expenses.actual_date <=', $to);
		$this->db->where('expenses.approved_status', '1');
		if (!empty($special_ids)) {
			$this->db->where_not_in('expenses.expense_category_id', $special_ids);
		}
		$this->db->order_by('expenses.actual_date', 'DESC');
		$this->db->order_by('expenses.expense_id', 'DESC');
		$rows = $this->db->get()->result_array();
		foreach ($rows as &$r) {
			$this->_enrich_profit_expense_row($r);
		}
		unset($r);
		return $rows;
	}

	private function _enrich_profit_expense_row(array &$r)
	{
		if (empty($r['category_name']) && !empty($r['name'])) {
			$r['category_name'] = $r['name'];
		} elseif (empty($r['name']) && !empty($r['category_name'])) {
			$r['name'] = $r['category_name'];
		}
		$img = isset($r['image']) ? $r['image'] : '';
		$r['image_url'] = $img ? $this->_upload_url($img) : null;
	}

	/**
	 * Legacy Accounts::expenses — special category expenses (approved).
	 * GET profit_special_expenses?campus_id&from&to
	 */
	public function profit_special_expenses()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		$from = $this->input->get('from');
		if (!$from) $from = $this->input->get('from_date');
		$to = $this->input->get('to');
		if (!$to) $to = $this->input->get('to_date');
		if ($campus_id <= 0 || !$from || !$to) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from, to required'), 400);
		}
		$this->load->model('account');
		$rows = array();
		if (isset($this->account) && method_exists($this->account, 'getExpenses')) {
			$rows = $this->account->getExpenses($from, $to, $campus_id);
			if (!is_array($rows)) $rows = array();
		}
		foreach ($rows as &$r) {
			$this->_enrich_profit_expense_row($r);
		}
		unset($r);
		$this->_json(array('success' => true, 'rows' => $rows, 'from' => $from, 'to' => $to));
	}

	/**
	 * Legacy Accounts::shift_fee_recovery
	 * GET profit_shift_fees?campus_id&type=deduction|earning
	 */
	public function profit_shift_fees()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		$type = $this->input->get('type');
		if ($type !== 'earning') $type = 'deduction';
		if ($campus_id <= 0) $this->_json(array('success' => false, 'message' => 'campus_id required'), 400);

		$details = array();
		$fees = array();
		if ($this->_table_exists('student_shift_details')) {
			if ($type === 'deduction') {
				$details = $this->db->query(
					"SELECT * FROM student_shift_details WHERE from_class = ? AND status = '0'",
					array($campus_id)
				)->result_array();
			} else {
				$details = $this->db->query(
					"SELECT * FROM student_shift_details
					 WHERE to_class = ? AND status = '0' AND (received_status = '0' OR received_status = 0)",
					array($campus_id)
				)->result_array();
			}
			$arr = array();
			foreach ($details as $entry) {
				$key = ($type === 'deduction') ? 'from_fee_ids' : 'to_fee_ids';
				$decoded = !empty($entry[$key]) ? json_decode($entry[$key], true) : null;
				if (is_array($decoded)) $arr = array_merge($arr, $decoded);
			}
			$arr = array_values(array_filter($arr));
			if (count($arr) && $this->_table_exists('payments')) {
				$placeholders = implode(',', array_fill(0, count($arr), '?'));
				$fees = $this->db->query(
					"SELECT payments.*, classes.name AS class_name, campuses.campus_name,
							students.first_name, students.last_name, students.roll_no
					 FROM payments
					 INNER JOIN students ON students.student_id = payments.student_id
					 INNER JOIN classes ON classes.class_id = students.class_id
					 INNER JOIN campuses ON classes.campus_id = campuses.campus_id
					 WHERE payments.challan_no IN ($placeholders)",
					$arr
				)->result_array();
			}
		}
		$this->_json(array(
			'success' => true,
			'type' => $type,
			'details' => $details,
			'fees' => is_array($fees) ? $fees : array(),
		));
	}

	/**
	 * Legacy Accounts::fee_recovery
	 * GET profit_fee_recovery?campus_id&from&to
	 */
	public function profit_fee_recovery()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		$from = $this->input->get('from');
		if (!$from) $from = $this->input->get('from_date');
		$to = $this->input->get('to');
		if (!$to) $to = $this->input->get('to_date');
		if ($campus_id <= 0 || !$from || !$to) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from, to required'), 400);
		}
		$this->load->model('account');
		$fees = array();
		$contractors = array();
		if (isset($this->account) && method_exists($this->account, 'getPayments')) {
			$fees = $this->account->getPayments($from, $to, $campus_id);
			if (!is_array($fees)) $fees = array();
		}
		if (isset($this->account) && method_exists($this->account, 'getPaymentsContractors')) {
			$contractors = $this->account->getPaymentsContractors($from, $to, $campus_id);
			if (!is_array($contractors)) $contractors = array();
		}
		$this->_json(array(
			'success' => true,
			'fees' => $fees,
			'contractors' => $contractors,
			'from' => $from,
			'to' => $to,
		));
	}

	/**
	 * Pending expenses for profit period (share campuses) — for Approve All UI.
	 * GET profit_pending_expenses?campus_id&from&to
	 */
	public function profit_pending_expenses()
	{
		$this->_assert_section('profit_distribution');
		$campus_id = (int)$this->input->get('campus_id');
		$from = $this->input->get('from');
		if (!$from) $from = $this->input->get('from_date');
		$to = $this->input->get('to');
		if (!$to) $to = $this->input->get('to_date');
		if ($campus_id <= 0 || !$from || !$to) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from, to required'), 400);
		}
		if (!$this->_table_exists('expenses')) {
			$this->_json(array('success' => true, 'rows' => array(), 'total' => 0));
		}
		$ids = $this->_profit_share_campus_ids($campus_id);
		$in = implode(',', array_map('intval', $ids));
		$dateCol = $this->_field_exists('expenses', 'actual_date') ? 'actual_date' : 'date';
		$sql = "SELECT expenses.*, campuses.campus_name, expense_category.name AS category_name
				FROM expenses
				LEFT JOIN campuses ON campuses.campus_id = expenses.campus_id
				LEFT JOIN expense_category ON expense_category.expense_category_id = expenses.expense_category_id
				WHERE expenses.campus_id IN ($in)
				  AND expenses.{$dateCol} >= ? AND expenses.{$dateCol} <= ?
				  AND (expenses.approved_status = '0' OR expenses.approved_status = 0)
				ORDER BY expenses.{$dateCol} DESC, expenses.expense_id DESC";
		$rows = $this->db->query($sql, array($from, $to))->result_array();
		$total = 0.0;
		foreach ($rows as &$r) {
			$total += (float)$r['amount'];
			$this->_enrich_profit_expense_row($r);
		}
		unset($r);
		$this->_json(array(
			'success' => true,
			'rows' => $rows,
			'total' => round($total, 2),
			'from' => $from,
			'to' => $to,
			'campus_ids' => $ids,
		));
	}

	/**
	 * Legacy Expenses::change_approve_status (single).
	 * POST profit_approve_expense — {expense_id, status: 1|2}
	 */
	public function profit_approve_expense()
	{
		$this->_assert_section('profit_distribution');
		$body = $this->_body();
		$expense_id = (int)(isset($body['expense_id']) ? $body['expense_id'] : 0);
		$status = isset($body['status']) ? (string)$body['status'] : '1';
		if ($expense_id <= 0) $this->_json(array('success' => false, 'message' => 'expense_id required'), 400);
		if ($status !== '1' && $status !== '2') {
			$this->_json(array('success' => false, 'message' => 'status must be 1 (approve) or 2 (reject)'), 422);
		}
		$exp = $this->db->query('SELECT * FROM expenses WHERE expense_id = ? LIMIT 1', array($expense_id))->row_array();
		if (!$exp) $this->_json(array('success' => false, 'message' => 'Expense not found'), 404);

		$last_edit = isset($body['last_edit']) ? $body['last_edit'] : $this->_actor_name();
		$this->db->where('expense_id', $expense_id)->update('expenses', array(
			'approved_status' => $status,
			'last_edit' => $last_edit,
		));

		if ($status === '2') {
			if ($this->_table_exists('cash_reversal')) {
				$this->db->insert('cash_reversal', array(
					'expense_id' => $expense_id,
					'amount' => (float)$exp['amount'],
					'reverse_by' => isset($this->current_user['user_id']) ? $this->current_user['user_id'] : 0,
					'created_at' => date('Y-m-d H:i:s'),
				));
			}
			if ($this->_table_exists('bank_reconciliation_statement')) {
				$this->db->where('expense_id', $expense_id)->update('bank_reconciliation_statement', array(
					'expense_id' => null,
				));
			}
		}
		$this->_json(array('success' => true, 'message' => 'Success', 'expense_id' => $expense_id, 'status' => $status));
	}

	/**
	 * Approve all pending expenses in profit window (share campuses).
	 * POST profit_approve_all_pending — {campus_id, from, to}
	 */
	public function profit_approve_all_pending()
	{
		$this->_assert_section('profit_distribution');
		$body = $this->_body();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$from = isset($body['from']) ? $body['from'] : (isset($body['from_date']) ? $body['from_date'] : '');
		$to = isset($body['to']) ? $body['to'] : (isset($body['to_date']) ? $body['to_date'] : '');
		if ($campus_id <= 0 || !$from || !$to) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from, to required'), 400);
		}
		$ids = $this->_profit_share_campus_ids($campus_id);
		$in = implode(',', array_map('intval', $ids));
		$dateCol = $this->_field_exists('expenses', 'actual_date') ? 'actual_date' : 'date';
		$pending = $this->db->query(
			"SELECT expense_id FROM expenses
			 WHERE campus_id IN ($in)
			   AND {$dateCol} >= ? AND {$dateCol} <= ?
			   AND (approved_status = '0' OR approved_status = 0)",
			array($from, $to)
		)->result_array();
		$last_edit = $this->_actor_name();
		$n = 0;
		foreach ($pending as $row) {
			$this->db->where('expense_id', (int)$row['expense_id'])->update('expenses', array(
				'approved_status' => '1',
				'last_edit' => $last_edit,
			));
			$n++;
		}
		$this->_json(array(
			'success' => true,
			'message' => $n ? ("Approved {$n} expense(s)") : 'No pending expenses',
			'approved_count' => $n,
		));
	}

	/**
	 * Legacy Accounts::insert_campus_profit
	 * POST insert_campus_profit — FormData or JSON with shares; settles payments + shifts.
	 */
	public function insert_campus_profit()
	{
		$this->_assert_section('profit_distribution');
		$body = $this->_body();
		$campus_id = (int)(isset($body['campus_id']) ? $body['campus_id'] : 0);
		$from_date = isset($body['from_date']) ? $body['from_date'] : (isset($body['from']) ? $body['from'] : '');
		$to_date = isset($body['to_date']) ? $body['to_date'] : (isset($body['to']) ? $body['to'] : '');
		if ($campus_id <= 0 || !$from_date || !$to_date) {
			$this->_json(array('success' => false, 'message' => 'campus_id, from_date, to_date required'), 400);
		}

		// Recompute server-side (do not trust client totals)
		$seat = $this->_profit_seat_expense($campus_id, $from_date, $to_date);
		$expense_share = (float)$seat['divided_expense'];
		$special = $this->_profit_special_expense($campus_id, $from_date, $to_date);
		$shift_deduct = $this->_profit_shift_deduction($campus_id);
		$total_expense = $shift_deduct + $expense_share + $special;
		$regular_recovery = $this->_profit_total_recovery($campus_id, $from_date, $to_date);
		$shift_earn = $this->_profit_shift_earning($campus_id);
		$total_recovery = $regular_recovery + $shift_earn;
		$net_profit = $total_recovery - $total_expense;

		if ($net_profit <= 0) {
			$this->_json(array('success' => false, 'message' => "Can't close due to Remaining Balance"), 422);
		}
		if ($this->_profit_not_approved($campus_id, $from_date, $to_date) > 0) {
			$this->_json(array('success' => false, 'message' => 'Kindly approve pending expenses to proceed Campus Profit Distribution'), 422);
		}

		$shares = isset($body['shares']) ? $body['shares'] : array();
		if (is_string($shares)) {
			$decoded = json_decode($shares, true);
			$shares = is_array($decoded) ? $decoded : array();
		}
		if (!is_array($shares) || !count($shares)) {
			// Build from campus_partners
			$shares = $this->_profit_partners_list($campus_id, $net_profit);
		}
		if (!count($shares)) {
			$this->_json(array('success' => false, 'message' => 'No partner shares to save'), 400);
		}

		$type = isset($body['close_type']) ? $body['close_type'] : (isset($body['section']) ? $body['section'] : 'bank');
		$tagged = ($type === 'cash') ? 'yes' : 'no';
		$record = $this->_upload_proof();
		if ($record === '' && !empty($body['proof_image'])) {
			$record = basename((string)$body['proof_image']);
		}
		if ($record === '' && !empty($body['record']) && is_string($body['record'])) {
			$record = basename($body['record']);
		}
		if ($record === '') {
			$this->_json(array('success' => false, 'message' => 'Upload document is required'), 422);
		}

		$ids = array();
		foreach ($shares as $share) {
			$user_id = (int)(isset($share['user_id']) ? $share['user_id'] : 0);
			if ($user_id <= 0) continue;
			$pct = (float)(isset($share['percentage']) ? $share['percentage'] : 0);
			$amt = isset($share['amount']) ? (float)$share['amount'] : round(($pct / 100.0) * $net_profit, 2);
			$row = array(
				'campus_id' => $campus_id,
				'from_date' => $from_date,
				'to_date' => $to_date,
				'total_expense' => $total_expense,
				'total_recovery' => $total_recovery,
				'net_profit' => $net_profit,
				'user_id' => $user_id,
				'amount' => $amt,
				'percentage' => $pct,
				'close_type' => $type,
				'tagged' => $tagged,
			);
			if ($record !== '') $row['record'] = $record;
			$this->db->insert('profit_distribution', $row);
			$ids[] = (int)$this->db->insert_id();
		}
		if (!count($ids)) {
			$this->_json(array('success' => false, 'message' => 'No partner shares to save'), 400);
		}

		$settlement_id = 0;
		if ($this->_table_exists('profit_distribution_date')) {
			$this->db->insert('profit_distribution_date', array(
				'campus_id' => $campus_id,
				'date' => $to_date,
			));
			$settlement_id = (int)$this->db->insert_id();
		}

		// Settle student shifts (legacy)
		if ($this->_table_exists('student_shift_details')) {
			$this->db->where(array('from_class' => $campus_id, 'status' => '0'))
				->update('student_shift_details', array('status' => '1'));
			$this->db->where(array('to_class' => $campus_id, 'received_status' => '0'))
				->update('student_shift_details', array('received_status' => '1'));
		}

		// Tag payments with settlement_id (legacy Account::getPayments*)
		if ($settlement_id > 0 && $this->_field_exists('payments', 'settlement_id')) {
			$this->load->model('account');
			if (isset($this->account) && method_exists($this->account, 'getPayments')) {
				$fees = $this->account->getPayments($from_date, $to_date, $campus_id);
				if (is_array($fees)) {
					foreach ($fees as $fee) {
						if (empty($fee['challan_no'])) continue;
						$this->db->where('challan_no', $fee['challan_no'])
							->update('payments', array('settlement_id' => $settlement_id));
					}
				}
			}
			if (isset($this->account) && method_exists($this->account, 'getPaymentsContractors')) {
				$cfees = $this->account->getPaymentsContractors($from_date, $to_date, $campus_id);
				if (is_array($cfees)) {
					foreach ($cfees as $fee) {
						if (empty($fee['challan_no'])) continue;
						$this->db->where('challan_no', $fee['challan_no'])
							->update('payments', array('settlement_id' => $settlement_id));
					}
				}
			}
		}

		$this->_json(array(
			'success' => true,
			'message' => 'Profit distribution saved',
			'ids' => $ids,
			'total_expense' => $total_expense,
			'total_recovery' => $total_recovery,
			'net_profit' => $net_profit,
		));
	}

	/**
	 * Legacy: Accounts::add_misc_income / insert_misc_income
	 * GET/POST misc_incomes
	 */
	public function misc_incomes()
	{
		$this->_assert_section('misc_income');
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$account = (int)(isset($body['account_id']) ? $body['account_id'] : 0);
			$title = isset($body['title']) ? $body['title'] : '';
			$description = isset($body['description']) ? $body['description'] : '';
			$amount = (float)(isset($body['amount']) ? $body['amount'] : 0);
			if ($account <= 0 || $amount <= 0 || $title === '') {
				$this->_json(array('success' => false, 'message' => 'account_id, title, amount required'), 400);
			}
			$picture = $this->_upload_proof();
			$this->db->insert('misc_incomes', array(
				'title' => $title,
				'description' => $description,
				'amount' => $amount,
				'account_id' => $account,
				'image' => $picture,
			));
			$misc_id = $this->db->insert_id();
			$date = date('Y-m-d');
			if ($this->_table_exists('transactions_history')) {
				$this->db->insert('transactions_history', array(
					'misc_id' => $misc_id,
					'to_account_id' => $account,
					'amount' => $amount,
					'debit_credit' => 'D',
					'proof_image' => $picture,
					'transaction_by' => $this->_actor_name(),
					'transaction_account_id' => $account,
					'reason' => "Miscellaneous Income ($title - $description - $date)",
					'created_at' => date('Y-m-d H:i:s'),
				));
			}
			$this->db->set('amount', 'amount + ' . $amount, false);
			$this->db->where('id', $account);
			$this->db->update('accounts');
			$this->_json(array('success' => true, 'id' => (int)$misc_id, 'message' => 'Misc income added'));
		}

		if (!$this->_table_exists('misc_incomes')) {
			$this->_json(array('success' => true, 'incomes' => array()));
		}
		$rows = $this->db->query(
			"SELECT misc_incomes.*, misc_incomes.amount AS amount, accounts.account_name
			 FROM misc_incomes
			 LEFT JOIN accounts ON accounts.id = misc_incomes.account_id
			 ORDER BY misc_incomes.id DESC
			 LIMIT 200"
		)->result_array();
		$this->_json(array('success' => true, 'incomes' => $rows));
	}

	/**
	 * Legacy: Loans::accounts_loans_list
	 * GET loans_accounts_queue
	 */
	public function loans_accounts_queue()
	{
		$this->_assert_section('loan_approval_accounts');
		if (!$this->_table_exists('loans')) {
			$this->_json(array('success' => true, 'loans' => array()));
		}
		$has_external = $this->_field_exists('loans', 'is_external');
		$name_sql = $has_external
			? "COALESCE(NULLIF(TRIM(loans.borrower_name), ''), CONCAT(users.first_name, ' ', users.last_name))"
			: "CONCAT(users.first_name, ' ', users.last_name)";
		$external_visibility_sql = '';
		if (!$this->_is_admin()) {
			$external_visibility_sql = $has_external
				? ' AND (COALESCE(loans.is_external, 0) = 0 AND loans.user_id <> 0)'
				: ' AND loans.user_id <> 0';
		}
		$rows = $this->db->query(
			"SELECT loans.*,
					users.first_name, users.last_name, users.cnic, users.mobile, users.emergency_no,
					users.campus_id AS user_campus_id,
					" . $name_sql . " AS staff_name,
					CONCAT(COALESCE(approver.first_name,''),' ',COALESCE(approver.last_name,'')) AS approved_by_name
			 FROM loans
			 " . ($has_external ? 'LEFT' : 'INNER') . " JOIN users ON loans.user_id = users.user_id
			 LEFT JOIN users approver ON approver.user_id = loans.updated_by
			 WHERE loans.status = 1 AND loans.cash_given IS NULL"
				. $external_visibility_sql . "
			 ORDER BY loans.id DESC"
		)->result_array();
		$out = array();
		foreach ($rows as $row) {
			$status = isset($row['status']) ? (string)$row['status'] : '';
			$status_label = 'PENDING';
			if ($status === '2') $status_label = 'REJECTED';
			elseif ($status === '1') $status_label = 'APPROVED';
			elseif ($status === '0') $status_label = 'PENDING';
			$row['status_label'] = $status_label;
			$row['months_applied'] = isset($row['months']) ? $row['months'] : (isset($row['in_month']) ? $row['in_month'] : null);
			$row['amount_applied'] = isset($row['amount_applied']) ? $row['amount_applied'] : (isset($row['amount']) ? $row['amount'] : 0);
			$row['loan_id'] = (int)$row['id'];
			if (!empty($row['undertaken_img'])) {
				$row['undertaken_image_url'] = rtrim(base_url(), '/') . '/uploads/' . ltrim((string)$row['undertaken_img'], '/');
			}
			$out[] = $row;
		}
		$this->_json(array('success' => true, 'loans' => $out));
	}

	/**
	 * Legacy: Loans::loans_accounts_approval
	 * POST loans_accounts_approve — {id, amount_given?, in_month?}
	 */
	public function loans_accounts_approve()
	{
		$this->_assert_section('loan_approval_accounts');
		$body = $this->_body();
		$loan_id = (int)(isset($body['id']) ? $body['id'] : (isset($body['loan_id']) ? $body['loan_id'] : 0));
		if ($loan_id <= 0) $this->_json(array('success' => false, 'message' => 'id required'), 400);

		$proof_image = $this->_upload_named('proof');
		if ($proof_image === '') {
			$proof_image = $this->_upload_named('image');
		}
		if ($proof_image === '') {
			$this->_json(array('success' => false, 'message' => 'Proof image is required'), 422);
		}
		$voice_file = $this->_upload_named('audio', 'loan_voice_');
		if ($voice_file === '') {
			$voice_file = $this->_upload_named('voice', 'loan_voice_');
		}
		$this->_ensure_loan_cash_given_voice_column();

		$loan = $this->db->query('SELECT * FROM loans WHERE id = ? LIMIT 1', array($loan_id))->row_array();
		if (!$loan) $this->_json(array('success' => false, 'message' => 'Loan not found'), 404);
		$is_external_loan = $this->_field_exists('loans', 'is_external')
			&& (!empty($loan['is_external']) || ((int)(isset($loan['user_id']) ? $loan['user_id'] : 0) === 0 && trim((string)(isset($loan['borrower_name']) ? $loan['borrower_name'] : '')) !== ''));
		if ($is_external_loan && !$this->_is_admin()) {
			$this->_json(array('success' => false, 'message' => 'Only an admin can issue an external person loan'), 403);
		}

		$default_amount = isset($loan['amount_approved']) && $loan['amount_approved'] !== '' && $loan['amount_approved'] !== null
			? (float)$loan['amount_approved']
			: (isset($loan['amount']) ? (float)$loan['amount'] : 0);
		$default_months = isset($loan['months_approved']) && (int)$loan['months_approved'] > 0
			? (int)$loan['months_approved']
			: (isset($loan['months']) && (int)$loan['months'] > 0
				? (int)$loan['months']
				: (isset($loan['in_month']) ? (int)$loan['in_month'] : 1));
		$approve_amount = isset($body['amount_given']) ? (float)$body['amount_given'] : $default_amount;
		$months = isset($body['in_month']) ? (int)$body['in_month'] : $default_months;
		if ($months < 1) $months = 1;
		if ($approve_amount <= 0) {
			$this->_json(array('success' => false, 'message' => 'amount_given required'), 400);
		}

		$uid = (int)$this->current_user['user_id'];
		$petty = $this->db->query(
			"SELECT * FROM petty_cash_college_wise WHERE assign_to = ? AND petty_status = '1' LIMIT 1",
			array($uid)
		)->row_array();
		$petty_bal = $petty ? $this->_petty_live_balance((int)$petty['id']) : 0;
		if ($petty_bal < $approve_amount) {
			$this->_json(array('success' => false, 'message' => 'You do not have enough petty cash'), 400);
		}

		$amountavg = $approve_amount / $months;
		$loan_patch = array(
			'cash_given' => $approve_amount,
			'give_through' => 'cash',
			'cash_given_by' => $uid,
		);
		if ($voice_file !== '' && $this->_field_exists('loans', 'cash_given_voice')) {
			$loan_patch['cash_given_voice'] = $voice_file;
		}
		$this->db->where('id', $loan_id)->update('loans', $loan_patch);

		$time = date('Y-m-d');
		for ($i = 1; $i <= $months; $i++) {
			if (isset($loan['type']) && $loan['type'] === 'ADVANCE') {
				$dead_line = $time;
			} else {
				$dead_line = date('Y-m-d', strtotime("+$i month", strtotime($time)));
			}
			$this->db->insert('loan_plan', array(
				'amount' => $amountavg,
				'due_date' => $dead_line,
				'loan_id' => $loan_id,
				'created_by' => $uid,
			));
		}

		$campus_id = isset($this->current_user['campus_id']) ? (int)$this->current_user['campus_id'] : 0;
		$cat = (isset($loan['type']) && $loan['type'] === 'ADVANCE') ? '30' : '31';
		$is_external = $this->_field_exists('loans', 'is_external')
			&& (!empty($loan['is_external']) || ((int)(isset($loan['user_id']) ? $loan['user_id'] : 0) === 0 && trim((string)(isset($loan['borrower_name']) ? $loan['borrower_name'] : '')) !== ''));
		$borrower_label = $is_external
			? trim((string)(isset($loan['borrower_name']) ? $loan['borrower_name'] : 'External Person'))
			: 'Employee';
		$this->db->insert('expenses', array(
			'campus_id' => $campus_id,
			'expense_category_id' => $cat,
			'title' => 'Advance / Loan',
			'date' => date('Y-m-d'),
			'amount' => $approve_amount,
			'purpose' => $is_external
				? ('Advance / Loan Given to ' . $borrower_label)
				: 'Advance / Loan Given to Employee',
			'user_id' => (int)(isset($loan['user_id']) ? $loan['user_id'] : 0),
			'loan_id' => $loan_id,
			'actual_date' => date('Y-m-d H:i:s'),
			'image' => $proof_image,
			'approved_status' => '1',
			'add_by_id' => $uid,
			'add_by' => $this->_actor_name(),
		));

		$this->db->set('remaining_amount', 'remaining_amount - ' . $approve_amount, false);
		$this->db->where('assign_to', $uid);
		$this->db->update('petty_cash_college_wise');

		$this->_json(array('success' => true, 'message' => 'Loan approved', 'id' => $loan_id));
	}

	/**
	 * Legacy: Accounts::advance
	 * GET advance_staff
	 */
	public function advance_staff()
	{
		$this->_assert_section('advance_system');
		$rows = $this->db->query(
			"SELECT user_id, first_name, last_name, campus_id, designation_id, department_id, status,
					CONCAT(first_name,' ',last_name) AS name
			 FROM users
			 WHERE status = '1'
			 ORDER BY first_name ASC, last_name ASC
			 LIMIT 2000"
		)->result_array();
		$this->_json(array('success' => true, 'staff' => $rows));
	}

	/**
	 * Legacy: Accounts::bulk_fee_creator
	 * GET bulk_fee_meta
	 */
	public function bulk_fee_meta()
	{
		$this->_assert_section('__admin__');
		$campuses = $this->db->query(
			'SELECT campus_id, campus_name FROM campuses WHERE status = 1 ORDER BY campus_name ASC'
		)->result_array();
		$classes = $this->db->query(
			'SELECT class_id, name, campus_id, course_id FROM classes ORDER BY name ASC'
		)->result_array();
		$this->_json(array(
			'success' => true,
			'meta' => array(
				'campuses' => $campuses,
				'classes' => $classes,
				'fee_types' => array('College Fee', 'Extra Fee', 'consulation fee'),
			),
		));
	}

	/**
	 * Legacy: Accounts::bulk_fee_creation
	 * POST bulk_fee_create — {class_id, fee_type, amount, dead_line, payment_comment?, special_comment?, fee_for?, exam_no?}
	 */
	public function bulk_fee_create()
	{
		$this->_assert_section('__admin__');
		$body = $this->_body();
		$class_id = (int)(isset($body['class_id']) ? $body['class_id'] : 0);
		$fee_type = isset($body['fee_type']) ? $body['fee_type'] : 'Extra Fee';
		$amount = (float)(isset($body['amount']) ? $body['amount'] : (isset($body['extra_fee']) ? $body['extra_fee'] : 0));
		$dead_line = isset($body['dead_line']) ? $body['dead_line'] : (isset($body['extra_fee_dead_line']) ? $body['extra_fee_dead_line'] : date('Y-m-d'));
		if ($class_id <= 0 || $amount <= 0) {
			$this->_json(array('success' => false, 'message' => 'class_id and amount required'), 400);
		}
		$students = $this->db->query(
			'SELECT student_id FROM students WHERE class_id = ?',
			array($class_id)
		)->result_array();
		$created = 0;
		foreach ($students as $student) {
			$challan = $this->_new_challan_no();
			$comment = isset($body['payment_comment']) ? $body['payment_comment'] : '';
			$plan = 'Custom Plan';
			if ($fee_type === 'Extra Fee' && !empty($body['fee_for'])) {
				$comment .= ' For ' . $body['fee_for'];
			}
			if ($fee_type === 'consulation fee') {
				$plan = 'consulation fee';
				$comment = 'This fee for next exam # ' . (isset($body['exam_no']) ? $body['exam_no'] : '') . ' ' . (isset($body['class']) ? $body['class'] : '');
			}
			$this->db->insert('payments', array(
				'amount' => $amount,
				'dead_line' => $dead_line,
				'student_id' => (int)$student['student_id'],
				'payment_plan' => $plan,
				'payment_comment' => $comment,
				'special_comment' => isset($body['special_comment']) ? $body['special_comment'] : '',
				'challan_no' => $challan,
				'add_by' => $this->_actor_name(),
				'last_edit' => $this->_actor_name(),
			));
			$created++;
		}
		$this->_json(array('success' => true, 'message' => "Created $created payments", 'created' => $created));
	}

	private function _new_challan_no()
	{
		for ($i = 0; $i < 20; $i++) {
			$n = mt_rand(1000, 999999999);
			$exists = $this->db->query('SELECT id FROM payments WHERE challan_no = ? LIMIT 1', array($n))->row_array();
			if (!$exists) return $n;
		}
		return mt_rand(100000000, 999999999);
	}

	/**
	 * Legacy: Mobile_application::add_how_to_use / insert_how_to_use (module=accounts)
	 * GET/POST how_to_use
	 */
	public function how_to_use()
	{
		$this->_assert_section('how_to_use');
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			$body = $this->_body();
			$title = isset($body['title']) ? $body['title'] : '';
			$detail = isset($body['detail']) ? $body['detail'] : (isset($body['description']) ? $body['description'] : '');
			if ($title === '') $this->_json(array('success' => false, 'message' => 'title required'), 400);
			$row = array(
				'module' => 'accounts',
				'title' => $title,
			);
			if ($this->_field_exists('how_to_use', 'detail')) $row['detail'] = $detail;
			elseif ($this->_field_exists('how_to_use', 'description')) $row['description'] = $detail;
			if ($this->_field_exists('how_to_use', 'created_at')) $row['created_at'] = date('Y-m-d H:i:s');
			$this->db->insert('how_to_use', $row);
			$this->_json(array('success' => true, 'id' => (int)$this->db->insert_id(), 'message' => 'Added'));
		}
		if (!$this->_table_exists('how_to_use')) {
			$this->_json(array('success' => true, 'items' => array()));
		}
		$rows = $this->db->query(
			"SELECT * FROM how_to_use WHERE module = 'accounts' ORDER BY id DESC"
		)->result_array();
		$this->_json(array('success' => true, 'items' => $rows));
	}
}
