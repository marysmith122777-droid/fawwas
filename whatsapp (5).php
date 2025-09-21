<?php
header("Content-Type: application/json");
include_once "server/conn.php";
require "server/controller.php";
require "server/api_call.php";
require_once "server/telegram_notify.php";

// Load env-like configuration from constants or server vars
$VERIFY_TOKEN = getenv('WHATSAPP_VERIFY_TOKEN') ?: '9jasubplug';
$WHATSAPP_TOKEN = getenv('WHATSAPP_TOKEN') ?: 'EAATz8pWmRdUBPS8LdDZBe1o6oLahNfoZBBZCdYt0lILmkgNrMjSVSDHA3nvevIjcX660Vj60lFPnI0WQnfvweYgbZA6z1tcSaBzKzcgdEHUJZBYvPmBaTONbqZA14SVdwxeBHwIccSr3SHvqWDFukjj8k9mY9pxMAFRjstv6quVaXUoXf7zyIuvnPSjzcZBfQZDZD';
$PHONE_NUMBER_ID = getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '844113382110440';

// Simple logger
function log_to_file($file, $content) {
	$line = is_string($content) ? $content : json_encode($content);
	file_put_contents(__DIR__ . "/{$file}", $line . "\n", FILE_APPEND);
}

// Time-based greeting function
function getTimeBasedGreeting() {
    $hour = (int)date('H');

    if ($hour >= 5 && $hour < 12) {
        return "Good Morning,";
    } elseif ($hour >= 12 && $hour < 17) {
        return "Good Afternoon,";
    } elseif ($hour >= 17 && $hour < 23) {
        return "Good Evening,";
    } else {
        // Covers 21:00–23:59 and 00:00–04:59
        return "Good Morning,";
    }
}

// Enhanced greeting message with time and love emoji
function getEnhancedGreeting($name = '') {
	$timeGreeting = getTimeBasedGreeting();
	$loveEmoji = "🥰";
	
	if ($name !== '') {
		return "{$timeGreeting} *{$name}* {$loveEmoji}";
	} else {
		return "{$timeGreeting} {$loveEmoji}";
	}
}

// Simple file-based session store per WhatsApp number
function session_path($from) {
	$dir = __DIR__ . '/sessions';
	if (!is_dir($dir)) {
		mkdir($dir, 0775, true);
	}
	return $dir . '/' . preg_replace('/[^0-9]/', '', $from) . '.json';
}

function get_session($from) {
	$path = session_path($from);
	if (file_exists($path)) {
		$data = json_decode(file_get_contents($path), true);
		return is_array($data) ? $data : [];
	}
	return [];
}

function save_session($from, $data) {
	$path = session_path($from);
	file_put_contents($path, json_encode($data));
}

function clear_session($from) {
	$path = session_path($from);
	if (file_exists($path)) {
		unlink($path);
	}
}

function is_valid_amount($text) {
	if (!preg_match('/^[0-9]{2,6}$/', $text)) return false;
	$amt = intval($text, 10);
	return $amt >= 50 && $amt <= 100000;
}

function is_valid_phone($text) {
	$digits = preg_replace('/[^0-9]/', '', $text);
	return strlen($digits) === 11 && preg_match('/^0[789]0|^0[789]1|^0[789]2|^0[789]3/', $digits) ? true : true; // keep simple; 11-digit NG
}

function phone_matches_network($digits, $network) {
	$digits = preg_replace('/[^0-9]/', '', $digits);
	if (strlen($digits) !== 11) return false;
	$prefix = substr($digits, 0, 4);
	$network = strtoupper(trim($network));
	$map = [
		'MTN' => ['0803','0806','0703','0706','0813','0810','0814','0816','0903','0906','0913','0916', '0707'],
		'AIRTEL' => ['0802','0808','0708','0812','0701','0902','0907','0901','0912'],
		'GLO' => ['0805','0807','0705','0811','0815','0905','0915'],
		'9MOBILE' => ['0809','0817','0818','0909','0908']
	];
	if (!isset($map[$network])) return false;
	return in_array($prefix, $map[$network], true);
}

// Normalize WhatsApp sender to NG local format (e.g., 234803... -> 0803...)
function wa_from_to_local_phone($from) {
	$digits = preg_replace('/[^0-9]/', '', (string)$from);
	if (strpos($digits, '234') === 0 && strlen($digits) >= 13) {
		return '0' . substr($digits, 3, 10);
	}
	if (strlen($digits) === 11 && $digits[0] === '0') {
		return $digits;
	}
	return $digits; // fallback
}

function find_user_by_phone($conn, $phone) {
	try {
		$digits = preg_replace('/[^0-9]/', '', (string)$phone);
		$last10 = substr($digits, -10);
		$variants = [];
		if (strlen($digits) === 11 && $digits[0] === '0') {
			$variants[] = $digits; // 0803...
			$variants[] = '234' . substr($digits, 1); // 234803...
			$variants[] = '+234' . substr($digits, 1); // +234803...
		}
		$variants[] = $last10; // last 10 as fallback

		// 1) Exact match attempts
		foreach ($variants as $v) {
			$stmt = $conn->prepare("SELECT unique_id, fname, lname, phone, status FROM regtable WHERE phone = ? LIMIT 1");
			if ($stmt) {
				$stmt->bind_param('s', $v);
				if ($stmt->execute()) {
					$res = $stmt->get_result();
					if ($row = $res->fetch_assoc()) {
						$stmt->close();
						log_to_file('wa_db.log', 'User found by exact match: ' . json_encode($row));
						return $row;
					}
				}
				$stmt->close();
			}
		}

		// 2) Match by last 10 digits using LIKE
		$like = '%' . $last10;
		$stmt = $conn->prepare("SELECT unique_id, fname, lname, phone, status FROM regtable WHERE phone LIKE ? LIMIT 1");
		if ($stmt) {
			$stmt->bind_param('s', $like);
			if ($stmt->execute()) {
				$res = $stmt->get_result();
				if ($row = $res->fetch_assoc()) {
					$stmt->close();
					log_to_file('wa_db.log', 'User found by LIKE last10: ' . json_encode($row));
					return $row;
				}
			}
			$stmt->close();
		}

		log_to_file('wa_db.log', 'No user found for digits: ' . $digits . ' last10:' . $last10);
		return false;
	} catch (Exception $e) {
		log_to_file('wa_db.log', 'Exception: ' . $e->getMessage());
		return false;
	}
}

// Helper: get airtime network id (reuse DATA provider ids like app code)
function get_airtime_network_id($conn, $network) {
	try {
		$net = strtoupper(trim($network));
		$stmt = $conn->prepare("SELECT provider_id FROM service_id WHERE service = 'DATA' AND provider = ? AND status = 'On' LIMIT 1");
		if (!$stmt) { return false; }
		$stmt->bind_param('s', $net);
		if (!$stmt->execute()) { $stmt->close(); return false; }
		$res = $stmt->get_result();
		$row = $res->fetch_assoc();
		$stmt->close();
		return $row['provider_id'] ?? false;
	} catch (Exception $e) {
		return false;
	}
}

// Helper: verify 4+ digit PIN against regtable for unique_id
function verify_user_pin($conn, $uniqueId, $pin) {
	try {
		if (!is_numeric($pin) || strlen($pin) < 4) return false;
		$stmt = $conn->prepare("SELECT pin FROM regtable WHERE unique_id = ? LIMIT 1");
		if (!$stmt) return false;
		$stmt->bind_param('s', $uniqueId);
		if (!$stmt->execute()) { $stmt->close(); return false; }
		$res = $stmt->get_result();
		$row = $res->fetch_assoc();
		$stmt->close();
		if (!$row) return false;
		return ((string)$pin === (string)$row['pin']);
	} catch (Exception $e) {
		return false;
	}
}

function map_network_input($input) {
	$t = strtoupper(trim($input));
	$map = [
		'1' => 'MTN',
		'2' => 'AIRTEL',
		'3' => 'GLO',
		'4' => '9MOBILE',
		'MTN' => 'MTN',
		'AIRTEL' => 'AIRTEL',
		'GLO' => 'GLO',
		'9MOBILE' => '9MOBILE',
		'9M' => '9MOBILE'
	];
	return $map[$t] ?? false;
}

function map_cable_input($input) {
	$t = strtoupper(trim($input));
	$map = [
		'1' => 'DStv',
		'2' => 'GOtv',
		'3' => 'Startime',
		'DSTV' => 'DStv',
		'GOTV' => 'GOtv',
		'STARTIME' => 'Startime',
		'DST' => 'DStv',
		'GOT' => 'GOtv',
		'STAR' => 'Startime'
	];
	return $map[$t] ?? false;
}

function get_cable_provider_id($conn, $provider) {
	try {
		$stmt = $conn->prepare("SELECT provider_id FROM service_id WHERE service = 'Cable_Tv' AND provider = ? AND status = 'On' LIMIT 1");
		if (!$stmt) { return false; }
		$stmt->bind_param('s', $provider);
		if (!$stmt->execute()) { $stmt->close(); return false; }
		$res = $stmt->get_result();
		$row = $res->fetch_assoc();
		$stmt->close();
		return $row['provider_id'] ?? false;
	} catch (Exception $e) {
		return false;
	}
}

function get_cable_plans($conn, $provider) {
	try {
		$stmt = $conn->prepare("SELECT service_id, name, amount, validity FROM service_details WHERE service = ? AND status = 'On' ORDER BY CAST(amount AS DECIMAL) ASC");
		if (!$stmt) { return []; }
		$stmt->bind_param('s', $provider);
		if (!$stmt->execute()) { $stmt->close(); return []; }
		$res = $stmt->get_result();
		$plans = [];
		while ($row = $res->fetch_assoc()) {
			$plans[] = [
				'service_id' => $row['service_id'],
				'name' => $row['name'],
				'amount' => $row['amount'],
				'validity' => $row['validity']
			];
		}
		$stmt->close();
		return $plans;
	} catch (Exception $e) { 
		return []; 
	}
}

function validate_iuc_for_provider($iuc, $provider) {
	// Basic IUC number format validation based on provider
	$iuc = preg_replace('/[^0-9]/', '', $iuc);
	
	if (strlen($iuc) < 5 || strlen($iuc) > 15) {
		return false;
	}
	
	// Provider-specific validation patterns based on actual IUC formats
	$patterns = [
		'DStv' => [
			'min_length' => 10,
			'max_length' => 15,
			'prefixes' => ['1', '2', '3', '4', '5', '6', '7', '8', '9'], // DSTV IUCs
			'description' => 'DSTV IUC numbers are typically 10-15 digits'
		],
		'GOtv' => [
			'min_length' => 10,
			'max_length' => 15,
			'prefixes' => ['1', '2', '3', '4', '5', '6', '7', '8', '9'], // GOTV IUCs
			'description' => 'GOTV IUC numbers are typically 10-15 digits'
		],
		'Startime' => [
			'min_length' => 10,
			'max_length' => 15,
			'prefixes' => ['1', '2', '3', '4', '5', '6', '7', '8', '9'], // Startime IUCs
			'description' => 'Startime IUC numbers are typically 10-15 digits'
		]
	];
	
	if (!isset($patterns[$provider])) {
		return true; // If provider not in our list, allow it (fallback)
	}
	
	$pattern = $patterns[$provider];
	
	// Check length
	if (strlen($iuc) < $pattern['min_length'] || strlen($iuc) > $pattern['max_length']) {
		return false;
	}
	
	// For now, we'll do basic validation since the API should handle provider-specific validation
	// The main issue is that the API might not be properly validating against the provider
	// This function provides an additional layer of validation
	
	// Check if IUC starts with valid prefix
	$firstDigit = substr($iuc, 0, 1);
	if (!in_array($firstDigit, $pattern['prefixes'])) {
		return false;
	}
	
	// Additional validation: Check if the IUC number looks reasonable
	// All digits should be numeric and the number should not be all zeros
	if (!ctype_digit($iuc) || intval($iuc) == 0) {
		return false;
	}
	
	return true;
}

function check_recent_iuc_usage($conn, $iuc, $currentProvider) {
	// Check if this IUC has been used with a different provider in the last 30 days
	try {
		$stmt = $conn->prepare("
			SELECT provider_name 
			FROM transactions 
			WHERE service = 'Cable Tv' 
			AND account_number = ? 
			AND provider_name != ? 
			AND status = 'success' 
			AND date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
			ORDER BY date DESC 
			LIMIT 1
		");
		
		if (!$stmt) {
			return false;
		}
		
		$stmt->bind_param('ss', $iuc, $currentProvider);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		
		return $row ? $row['provider_name'] : false;
	} catch (Exception $e) {
		return false;
	}
}

function verify_cable_iuc($conn, $providerId, $iuc) {
	// This function mimics the same verification process as cable.php
	// It calls the same API endpoint that cable.php uses
	
	try {
		// Check if service is available
		$checkService = Control::siteService($conn, 'Cable_Tv');
		if ($checkService['status'] !== true) {
			return [
				'status' => false,
				'msg' => $checkService['msg']
			];
		}
		
		// Call the same API verification that cable.php uses
		$verify = Api::verify_cable($conn, $providerId, $iuc);
		
		// Return the result in the same format as cable.php expects
		return $verify;
		
	} catch (Exception $e) {
		return [
			'status' => false,
			'msg' => 'Verification failed. Please try again.'
		];
	}
}

function get_betting_provider_id($conn, $provider) {
	try {
		$stmt = $conn->prepare("SELECT provider_id FROM service_id WHERE service = 'Betting' AND provider = ? AND status = 'On' LIMIT 1");
		if (!$stmt) { return false; }
		$stmt->bind_param('s', $provider);
		if (!$stmt->execute()) { $stmt->close(); return false; }
		$res = $stmt->get_result();
		$row = $res->fetch_assoc();
		$stmt->close();
		return $row['provider_id'] ?? false;
	} catch (Exception $e) {
		return false;
	}
}

function get_betting_providers($conn) {
	try {
		$stats = "On";
		$ser = "Betting";
		$sql = "SELECT * FROM service_id WHERE service = ? AND status = ? ORDER BY ab ASC";
		$stmt = $conn->prepare($sql);
		if (!$stmt) { return []; }
		$stmt->bind_param("ss", $ser, $stats);
		if (!$stmt->execute()) { $stmt->close(); return []; }
		$query = $stmt->get_result();
		$stmt->close();
		
		$providers = [];
		if($query->num_rows > 0){
			while($row = $query->fetch_assoc()){
				$providers[] = $row;
			}
		}
		return $providers;
	} catch (Exception $e) {
		return [];
	}
}

function verify_betting_id($conn, $providerId, $bettingNo) {
	// This function mimics the same verification process as betting.php
	// It calls the same API endpoint that betting.php uses
	
	try {
		// Check if service is available
		$checkService = Control::siteService($conn, 'Betting');
		if ($checkService['status'] !== true) {
			return [
				'status' => false,
				'msg' => $checkService['msg']
			];
		}
		
		// Call the same API verification that betting.php uses
		$verify = Api::verify_betting($conn, $providerId, $bettingNo);
		
		// Return the result in the same format as betting.php expects
		return $verify;
		
	} catch (Exception $e) {
		return [
			'status' => false,
			'msg' => 'Verification failed. Please try again.'
		];
	}
}


// Helpers for Data purchase
function get_data_types($conn, $network) {
	try {
		$stmt = $conn->prepare("SELECT DISTINCT type_name FROM available_types WHERE service = ? AND status = 'On' ORDER BY type_name ASC");
		if (!$stmt) { return []; }
		$stmt->bind_param('s', $network);
		if (!$stmt->execute()) { $stmt->close(); return []; }
		$res = $stmt->get_result();
		$types = [];
		while ($row = $res->fetch_assoc()) { $types[] = $row['type_name']; }
		$stmt->close();
		return $types;
	} catch (Exception $e) { return []; }
}

function get_data_plans_for_type($conn, $network, $type) {
	try {
		$stmt = $conn->prepare("SELECT service_id, name, plan, amount, validity FROM service_details WHERE service = ? AND name = ? AND status = 'On' ORDER BY CAST(amount AS DECIMAL) ASC");
		if (!$stmt) { return []; }
		$stmt->bind_param('ss', $network, $type);
		if (!$stmt->execute()) { $stmt->close(); return []; }
		$res = $stmt->get_result();
		$plans = [];
		while ($row = $res->fetch_assoc()) {
			$plans[] = [
				'id' => $row['service_id'],
				'name' => $row['name'],
				'plan' => $row['plan'],
				'amount' => $row['amount'],
				'validity' => $row['validity']
			];
		}
		$stmt->close();
		return $plans;
	} catch (Exception $e) { return []; }
}

// Helper: check transaction status by reference
function check_transaction_status($conn, $reference) {
	try {
		$stmt = $conn->prepare("SELECT status, amount, type, description, date, created_at FROM transaction WHERE reference = ? LIMIT 1");
		if (!$stmt) { return false; }
		$stmt->bind_param('s', $reference);
		if (!$stmt->execute()) { $stmt->close(); return false; }
		$res = $stmt->get_result();
		$row = $res->fetch_assoc();
		$stmt->close();
		if (!$row) return false;
		return [
			'status' => $row['status'] ?? '',
			'amount' => $row['amount'] ?? 0,
			'type' => $row['type'] ?? '',
			'description' => $row['description'] ?? '',
			'created_at' => !empty($row['date']) ? $row['date'] : ($row['created_at'] ?? '')
		];
	} catch (Exception $e) { return false; }
}

// Helper: redeem gift card coupon
function redeem_giftcard_coupon($conn, $uniqueId, $code) {
	try {
		// Validate format
		if (!preg_match('/^[A-Z0-9]{12}$/', $code)) {
			return [ 'success' => false, 'error' => 'Invalid coupon code format. Use 12 uppercase letters/numbers.' ];
		}

		$conn->begin_transaction();
		// Fetch user bal and status
		$ust = $conn->prepare("SELECT bal, status FROM regtable WHERE unique_id = ? LIMIT 1");
		if (!$ust) { $conn->rollback(); return [ 'success' => false, 'error' => 'User not found' ]; }
		$ust->bind_param('s', $uniqueId);
		$ust->execute();
		$urow = $ust->get_result()->fetch_assoc();
		$ust->close();
		if (!$urow) { $conn->rollback(); return [ 'success' => false, 'error' => 'User not found' ]; }
		if (($urow['status'] ?? '') !== 'VERIFIED') { $conn->rollback(); return [ 'success' => false, 'error' => 'Your account is not verified' ]; }

		// Lock coupon row
		$st = $conn->prepare("SELECT id, amount, note FROM coupon_codes WHERE code = ? AND is_used = 0 FOR UPDATE");
		if (!$st) { $conn->rollback(); return [ 'success' => false, 'error' => 'Coupon not available' ]; }
		$st->bind_param('s', $code);
		$st->execute();
		$res = $st->get_result();
		$coupon = $res->fetch_assoc();
		$st->close();
		if (!$coupon) { $conn->rollback(); return [ 'success' => false, 'error' => 'Invalid or already used coupon code' ]; }

		$amount = (float)$coupon['amount'];
		// Mark coupon used
		$up = $conn->prepare("UPDATE coupon_codes SET is_used = 1, used_by = ?, used_at = NOW() WHERE id = ?");
		$up->bind_param('si', $uniqueId, $coupon['id']);
		if (!$up->execute()) { $up->close(); $conn->rollback(); return [ 'success' => false, 'error' => 'Error updating coupon status' ]; }
		$up->close();

		// Credit balance
		$balUpd = Control::updateBalance($conn, $uniqueId, 'credit', $amount);
		if (!$balUpd || ($balUpd['status'] ?? false) === false) { $conn->rollback(); return [ 'success' => false, 'error' => ($balUpd['msg'] ?? 'Balance update failed') ]; }

		$reference = Control::generateId('9SPGIFTCARD', 5);
		$description = "You have successfully redeemed a gift card coupon worth ₦{$amount}. The funds have been credited to your account.";
		// Insert transaction
		$ins = Control::insertTransaction(
			$conn,
			$uniqueId,
			$reference,
			'GiftCard Redeem',
			'',
			'',
			'success',
			$urow['bal'],
			$urow['bal'] + $amount,
			$amount,
			'',
			$description,
			date('D, d-M-Y h:i a')
		);
		if (!$ins || ($ins['status'] ?? false) === false) { $conn->rollback(); return [ 'success' => false, 'error' => ($ins['msg'] ?? 'Transaction save failed') ]; }

		// Update note on transaction
		$note = isset($coupon['note']) ? $coupon['note'] : '';
		$nt = $conn->prepare("UPDATE transaction SET note = ? WHERE reference = ?");
		$nt->bind_param('ss', $note, $reference);
		$nt->execute();
		$nt->close();

		$conn->commit();
		return [ 'success' => true, 'amount' => $amount, 'reference' => $reference, 'new_balance' => ((float)$urow['bal']) + $amount ];
	} catch (Exception $e) {
		$conn->rollback();
		return [ 'success' => false, 'error' => 'Redemption error: ' . $e->getMessage() ];
	}
}

// Enhanced network status constants and checker (aligned with process.php)
define('COOLDOWN_SECONDS', 180); // 3 minutes cooldown
define('FAILURE_THRESHOLDS', [
    'unstable' => 5,
    'fluctuating' => 3,
    'slow' => 1
]);

function checkNetworkStatus($conn, $network = null) {
    try {
        if (!$conn || $conn->connect_error) {
            return false;
        }

        $current_time = time();
        $thirty_minutes_ago = date('Y-m-d H:i:s', $current_time - 1800);

        $response = [
            'statuses' => [],
            'timestamp' => date('Y-m-d H:i:s', $current_time)
        ];

        $networks = $network ? [$network] : ['MTN', 'AIRTEL', 'GLO', '9MOBILE'];

        foreach ($networks as $net) {
            try {
                // Ensure tables exist
                $tableCheck = $conn->query("SHOW TABLES LIKE 'service_id'");
                if ($tableCheck->num_rows === 0) {
                    throw new Exception('Required table service_id not found');
                }

                // Active provider check
                $stmt = $conn->prepare("SELECT * FROM service_id WHERE service = 'DATA' AND provider = ? AND status = 'On'");
                if (!$stmt) { throw new Exception('Prepare failed: ' . $conn->error); }
                $stmt->bind_param('s', $net);
                if (!$stmt->execute()) { $stmt->close(); throw new Exception('Execute failed: ' . $stmt->error); }
                $result = $stmt->get_result();
                $isActive = $result->num_rows > 0;
                $stmt->close();

                // Transactions check (last 30 mins)
                $tableCheck = $conn->query("SHOW TABLES LIKE 'transaction'");
                if ($tableCheck->num_rows === 0) {
                    throw new Exception('Required table transaction not found');
                }
                $stmt = $conn->prepare("SELECT status, created_at FROM transaction WHERE network = ? AND type = 'Data' AND created_at >= ? ORDER BY created_at DESC");
                if (!$stmt) { throw new Exception('Prepare failed: ' . $conn->error); }
                $stmt->bind_param('ss', $net, $thirty_minutes_ago);
                if (!$stmt->execute()) { $stmt->close(); throw new Exception('Execute failed: ' . $stmt->error); }
                $transactions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();

                $successCount = 0;
                $failureCount = 0;
                $lastFailureTime = 0;
                $consecutiveFailures = 0;
                $maxConsecutiveFailures = 0;
                $slowTransactions = 0;

                foreach ($transactions as $tx) {
                    if ($tx['status'] === 'success') {
                        $successCount++;
                        $consecutiveFailures = 0;
                    } elseif ($tx['status'] === 'slow') {
                        $slowTransactions++;
                        $consecutiveFailures = 0;
                    } else {
                        $failureCount++;
                        $consecutiveFailures++;
                        $maxConsecutiveFailures = max($maxConsecutiveFailures, $consecutiveFailures);
                        $lastFailureTime = max($lastFailureTime, strtotime($tx['created_at']));
                    }
                }

                $status = 'stable';
                $message = '';

                if (!$isActive) {
                    $status = 'unstable';
                    $message = 'Network is currently unavailable';
                } elseif (count($transactions) === 0) {
                    $status = 'stable';
                    $message = 'No recent transactions';
                } else {
                    $timeSinceLastFailure = $current_time - $lastFailureTime;
                    $inCooldown = $timeSinceLastFailure < COOLDOWN_SECONDS;

                    if ($inCooldown) {
                        $status = 'unstable';
                        $message = 'Network is in cooldown period';
                    } elseif ($maxConsecutiveFailures >= FAILURE_THRESHOLDS['unstable']) {
                        $status = 'unstable';
                        $message = 'High failure rate detected';
                    } elseif ($maxConsecutiveFailures >= FAILURE_THRESHOLDS['fluctuating']) {
                        $status = 'fluctuating';
                        $message = 'Some transaction failures detected';
                    } elseif ($maxConsecutiveFailures >= FAILURE_THRESHOLDS['slow']) {
                        $status = 'slow';
                        $message = 'Network is experiencing delays';
                    } else {
                        $status = 'stable';
                        $message = 'Network is operating normally';
                    }
                }

                $timeSinceLastFailure = $current_time - $lastFailureTime;
                $inCooldown = $timeSinceLastFailure < COOLDOWN_SECONDS;

                $response['statuses'][$net] = [
                    'status' => $status,
                    'message' => $message,
                    'success_count' => $successCount,
                    'slow_count' => $slowTransactions,
                    'failure_count' => $failureCount,
                    'max_consecutive_failures' => $maxConsecutiveFailures,
                    'last_failure' => $lastFailureTime ? date('Y-m-d H:i:s', $lastFailureTime) : null,
                    'total_transactions' => count($transactions),
                    'in_cooldown' => $inCooldown,
                    'cooldown_remaining' => max(0, COOLDOWN_SECONDS - $timeSinceLastFailure)
                ];
            } catch (Exception $e) {
                $response['statuses'][$net] = [
                    'status' => 'unknown',
                    'message' => 'Unable to determine status: ' . $e->getMessage(),
                    'error' => $e->getMessage()
                ];
            }
        }

        if ($network) {
            return isset($response['statuses'][$network]) ? $response['statuses'][$network] : [
                'status' => 'unknown',
                'message' => 'Network status unavailable'
            ];
        }

        return $response;
    } catch (Exception $e) {
        return false;
	}
}

// Helper: network status (simple)
function get_network_status($conn, $specific = null) {
	$providers = $specific ? [strtoupper($specific)] : ['MTN','AIRTEL','GLO','9MOBILE'];
	$statuses = [];
	foreach ($providers as $p) {
		try {
			$stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM service_id WHERE service = 'DATA' AND provider = ? AND status = 'On'");
			if (!$stmt) { $statuses[$p] = ['status' => 'unknown', 'message' => 'db error']; continue; }
			$stmt->bind_param('s', $p);
			if (!$stmt->execute()) { $stmt->close(); $statuses[$p] = ['status' => 'unknown', 'message' => 'db exec']; continue; }
			$res = $stmt->get_result()->fetch_assoc();
			$stmt->close();
			$active = ((int)($res['cnt'] ?? 0)) > 0;
			$statuses[$p] = ['status' => $active ? 'stable' : 'unstable', 'message' => $active ? 'Operating normally' : 'Unavailable'];
		} catch (Exception $e) {
			$statuses[$p] = ['status' => 'unknown', 'message' => 'error'];
		}
	}
	return $statuses;
}

// GET: Verification
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
	if (isset($_GET['hub_challenge']) && isset($_GET['hub_verify_token'])) {
		if ($_GET['hub_verify_token'] === $VERIFY_TOKEN) {
			echo $_GET['hub_challenge'];
			exit;
		}
		http_response_code(403);
		echo "Token mismatch";
		exit;
	}
	// Health check
	echo json_encode(['status' => 'ok']);
	exit;
}

// POST: Incoming messages
$raw = file_get_contents("php://input");
$input = json_decode($raw, true);
log_to_file('wa_raw.log', $raw);

if (!empty($input['entry'][0]['changes'][0]['value']['messages'])) {
	$message = $input['entry'][0]['changes'][0]['value']['messages'][0];
	$from = $message['from'] ?? '';
	$text = strtolower(trim($message['text']['body'] ?? ''));
	log_to_file('wa_messages.log', "From: {$from} - {$text}");




$menuId = null;
if (isset($message['type']) && $message['type'] === 'interactive') {
    $interactive = $message['interactive'];

    if ($interactive['type'] === 'list_reply') {
        $menuId = $interactive['list_reply']['id'];
    } elseif ($interactive['type'] === 'button_reply') {
        $menuId = $interactive['button_reply']['id'];
    }
}



	// User lookup by phone in regtable
	$localPhone = wa_from_to_local_phone($from);
	log_to_file('wa_flow.log', 'Incoming from:' . $from . ' local:' . $localPhone . ' text:' . $text);
	$user = find_user_by_phone($conn, $localPhone);
	if (!$user) {
		$ss = get_session($from);
		if ($text === 'signup' && (($ss['flow'] ?? '') !== 'signup')) {
			$state = [ 'flow' => 'signup', 'step' => 'fname' ];
			save_session($from, $state);
			sendReply($from, "📝 Let's create your 9jasubplug account.\n\nWhat's your First Name?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			echo json_encode(["status" => "signup_start"]);
			return;
		}
		
		// Handle Sign-Up button click
elseif ($menuId === 'signup_whatsapp' && (($ss['flow'] ?? '') !== 'signup')) {
    $state = ['flow' => 'signup', 'step' => 'fname'];
    save_session($from, $state);
    sendReply(
        $from,
        "📝 Let's create your 9jasubplug account.\n\nWhat's your First Name?",
        $WHATSAPP_TOKEN,
        $PHONE_NUMBER_ID
    );
    echo json_encode(["status" => "signup_start"]);
    return;
} 



// Handle session cancellation
if (trim($text) === '#' && (($ss['flow'] ?? '') === 'signup')) {
    // Clear the signup session
    save_session($from, null);  // or however you clear the session

    $msg = "❌ Your signup process has been canceled.\n\nYou can click the button below to go back to the main menu.";

    // Main Menu button
    $buttons = [
        [
            "type" => "reply",
            "id" => "hi",
            "title" => "GET STARTED"
        ]
    ];

    sendReply(
        $from,
        $msg,
        $WHATSAPP_TOKEN,
        $PHONE_NUMBER_ID,
        'buttons',
        null,
        $buttons
    );

    echo json_encode(["status" => "signup_canceled"]);
    return;
}

		
		
		if (!empty($ss) && ($ss['flow'] ?? '') === 'signup') {
			$step = $ss['step'] ?? '';
			if ($step === 'fname') {
				$fname = trim($text);
				if ($fname === '') { sendReply($from, "Please enter a valid first name.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				else { $ss['fname'] = ucfirst($fname); $ss['step'] = 'lname'; save_session($from, $ss); sendReply($from, "Great! What's your Last Name?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				echo json_encode(["status" => "signup_progress"]); return;
			}
			if ($step === 'lname') {
				$lname = trim($text);
				if ($lname === '') { sendReply($from, "Please enter a valid last name.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				else { $ss['lname'] = ucfirst($lname); $ss['step'] = 'email'; save_session($from, $ss); sendReply($from, "What is your Email?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				echo json_encode(["status" => "signup_progress"]); return;
			}
		if ($step === 'email') {
    $email = trim($text);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { sendReply($from, "❌ Invalid email. Please enter a valid email address.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
    $allowedDomains = ['gmail.com','email.com'];
    $domain = strtolower(substr(strrchr($email, "@"), 1));
    if (!in_array($domain, $allowedDomains)) { sendReply($from, "❌ Only Gmail or  addresses are accepted.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
		else { $ss['email'] = $email; $ss['step'] = 'pin'; save_session($from, $ss); sendReply($from, "🔐 Create a 4-digit PIN (numbers only *Zero not allowed*).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				echo json_encode(["status" => "signup_progress"]); return;
			}
			if ($step === 'pin') {
				$pin = preg_replace('/[^1-9]/', '', $text);
				if (strlen($pin) < 4) { sendReply($from, "❌ PIN must be at least 4 digits.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				else { $ss['pin'] = $pin; $ss['step'] = 'password'; save_session($from, $ss); sendReply($from, "🔒 Create a password (min 8 characters *e.g Faridah1@*).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				echo json_encode(["status" => "signup_progress"]); return;
			}
			if ($step === 'password') {
				$pwd = trim($text);
				if (strlen($pwd) < 8) { sendReply($from, "❌ Password too short. Enter at least 8 characters.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				else { $ss['password'] = $pwd; $ss['step'] = 'referral'; save_session($from, $ss); sendReply($from, "Do you have a Referral ID? If yes, enter it. Otherwise, type - or *skip* or * to skip.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
				echo json_encode(["status" => "signup_progress"]); return;
			}
			if ($step === 'referral') {
				$ref = trim($text);
				$ss['referral'] = (in_array(strtolower($ref), ['-','skip','*'], true) ? '' : $ref);
				$ss['step'] = 'promo';
				save_session($from, $ss);
				sendReply($from, "Enter Promo Code (optional). Type - or *skip* or * to skip.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				echo json_encode(["status" => "signup_progress"]); return;
			}
			if ($step === 'promo') {
				$ss['promo'] = (in_array(strtolower(trim($text)), ['-','skip','*'], true) ? '' : strtoupper(trim($text)));
				// Attempt signup
				try {
					$site = Control::site($conn);
					$check = Control::siteService($conn, 'SIGNUP');
					if (($check['status'] ?? false) !== true) { clear_session($from); sendReply($from, $check['msg'] ?? 'Signup temporarily unavailable.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); echo json_encode(["status"=>"signup_end"]); return; }
					$fname = $ss['fname']; $lname = $ss['lname']; $email = $ss['email']; $pin = $ss['pin']; $password = $ss['password'];
					$phone = $localPhone; $user_id = '9SP' . substr(str_shuffle('1234567890ABCDEFGHIJKLMNOPQRSTUVWXYZA4G5H8H5J9M4N6V1GJBL'), 0, 7);
					$api_key = substr(str_shuffle('1234567890AaBbCcDdEeFfGgHhIiJjKkLlMmNnOoPpQqRrSsTtUuVvWwXxYyZzA4G5H8H5J9M4N6V1GJBL6hK7MO'), 0, 60);
					$ip = $_SERVER['REMOTE_ADDR'] ?? '';
					$insert = Control::insertSignup($conn, $user_id, $email, $phone, $fname, $lname, '', '', '', '', $password, $site['register_bonus'] ?? 0, $pin, $api_key, 'avatar.png', 'Off', 'Off', 'subscriber', 'VERIFIED', date('D, d-M-Y h:i:s a'), $ip);
					$res = is_string($insert) ? json_decode($insert, true) : $insert;
					if (!$res || ($res['status'] ?? false) === false) { clear_session($from); sendReply($from, $res['msg'] ?? 'Signup failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); echo json_encode(["status"=>"signup_end"]); return; }
					Control::insertVerification($conn, $user_id);
					if (!empty($ss['referral'])) { $check_r = Control::fetchDetail($conn, $ss['referral']); if (($check_r['status'] ?? false) === true) { Control::insertReferral($conn, $check_r['unique_id'], $user_id, ($site['referral_bonus'] ?? 0), date('D d-M-Y h:i:s a')); } }
					clear_session($from);
					$greet = getEnhancedGreeting($fname . ' ' . $lname);
					sendReply($from, "✅ Account created successfully!\n\nEmail: {$email}\nPhone: {$phone}\n{$greet}\n\n👉 Please visit the website or app to complete your profile and KYC.\n\n• *App:* https://play.google.com/store/apps/details?id=com.app.njasubplug\n\n• *Website:* https://www.9jasubplug.com.ng", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
					
					// send a sticker along with the message
$stickerId = "1320991256129963"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
					echo json_encode(["status"=>"signup_end"]); return;
				} catch (Exception $e) {
					clear_session($from);
					sendReply($from, "⚠️ Error creating account. Please try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					echo json_encode(["status"=>"signup_end"]); return;
				}
			}
		}
// Handle unregistered user greeting via text or hi button
if (
    $text === 'hi' || $text === 'hello' || $text === 'hi flexy' || $text === 'hi flexy 🖐🏾' || $text === 'signup' ||
    $menuId === 'hi' // Detect hi button click
) {
    $greet = getEnhancedGreeting();

    $msg = "{$greet}\n\nWe couldn't find your number " . $localPhone . " in our records.\n\n" .
           "Create an account to continue:\n\n" .
           "• *Download App:* https://play.google.com/store/apps/details?id=com.app.njasubplug\n\n" .
           "• *Visit Website:* www.9jasubplug.com.ng\n\n" .
           "Or click the button below to register here on WhatsApp:";

    // Sign-Up reply button
    $buttons = [
        [
            "type" => "reply",
            "id" => "signup_whatsapp",
            "title" => "📝 Sign Up"
        ]
    ];

    sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID, 'buttons', null, $buttons);
}


echo json_encode(["status" => "no_user"]);
return;
}

	// Global access gate: allow only VERIFIED users to proceed
	$statusVal = strtoupper(trim($user['status'] ?? ''));
	if ($statusVal !== 'VERIFIED') {
		// Only respond to specific commands for unverified users
		if ($text === 'hi' || $text === 'hello' || $text === 'hi flexy' || $text === 'hi flexy 🖐🏾' || $text === 'status') {
			$msg = "⚠️ Your account status is: " . ($user['status'] ?? 'Unknown') . ".\n\n" .
				"Access to services is restricted until your account is verified.\n\n" .
				"Please complete your KYC verification in the dashboard/app or contact support.\n\n" .
				"• *Download App:* https://play.google.com/store/apps/details?id=com.app.njasubplug\n\n" .
				"• *Visit Website:* https://www.9jasubplug.com.ng";
			sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		}
		echo json_encode(["status" => "forbidden", "reason" => "account_not_verified"]);
		return;
	}

	// Ensure regtable has WhatsApp tracking columns and mark as connected
	try {
		// Add columns if missing (MariaDB 10.11 supports IF NOT EXISTS)
		$conn->query("ALTER TABLE regtable ADD COLUMN IF NOT EXISTS connection_status VARCHAR(32) DEFAULT 'not connected'");
		$conn->query("ALTER TABLE regtable ADD COLUMN IF NOT EXISTS whatsapp VARCHAR(32) NULL");
		$conn->query("ALTER TABLE regtable ADD COLUMN IF NOT EXISTS whatsapp_id VARCHAR(64) NULL");
	} catch (Exception $e) {
		log_to_file('wa_db.log', 'ALTER TABLE error: ' . $e->getMessage());
	}

	try {
		$upd = $conn->prepare("UPDATE regtable SET connection_status = 'connected', whatsapp = ?, whatsapp_id = ? WHERE phone = ? LIMIT 1");
		if ($upd) {
			$whatsPhone = preg_replace('/[^0-9]/', '', (string)$from);
			$whatsId = $user['unique_id'] ?? '';
			$upd->bind_param('sss', $whatsPhone, $whatsId, $user['phone']);
			if (!$upd->execute()) {
				log_to_file('wa_db.log', 'Update whatsapp columns failed: ' . $upd->error);
			}
			$upd->close();
		} else {
			log_to_file('wa_db.log', 'Prepare update whatsapp columns failed: ' . $conn->error);
		}
	} catch (Exception $e) {
		log_to_file('wa_db.log', 'Update exception: ' . $e->getMessage());
	}

	// Previously auto-welcomed users without a command. Disabled to avoid unsolicited messages.

	$menu = "\nBelow are the services you can access.\n" .
    "Please choose an option: *Reply with menu Letter*\n\n" .
    "*A.* 📶 Buy Data\n" .
    "*B.* 📞 Buy Airtime\n" .
    "*C.* 💰 Check Balance\n" .
    "*D.* 🔄 Wallet Top-up\n" .
    "*E.* 📄 Check Transaction Status\n" .
    "*F.* 🎟️ Redeem 9jasubplug Coupon\n" .
    "*G.* 📶 Check Network Status\n" .
    "*H.* 🧾 My Referral Code\n" .
    "*I.* 💸 Send Money\n" .
    "*J.* 📺 Cable TV\n" .
    "*K.* 🎯 Fund Betting\n" .
    "*L.* 👤 Contact Us\n\n" .
    "🌐 Other Services: www.9jasubplug.com.ng";

	// Handle cancel/reset
	if ($text === 'cancel' || $text === 'stop' || $text === 'menu' || $text === '#') {
		clear_session($from);
		$name = trim((string)($user['fname'] ?? '') . ' ' . (string)($user['lname'] ?? ''));
		$greet = getEnhancedGreeting($name);
		$msg ="" /*"✅ Session cleared.\n\n"*/ . $greet . "\n" . $menu;
		sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Greeting and menu
	elseif ($text === 'hi' || $text === 'hello' || $text === 'hi flexy' || $text === 'hi flexy 🖐🏾') {
		$name = trim((string)($user['fname'] ?? '') . ' ' . (string)($user['lname'] ?? ''));
		$greet = getEnhancedGreeting($name);
		$msg = $greet . "\n" . $menu;
		sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	
	
	// Handle Main Menu button click
elseif ($menuId === 'main_menu') {
    $name = trim((string)($user['fname'] ?? '') . ' ' . (string)($user['lname'] ?? ''));
    $greet = getEnhancedGreeting($name);
    $msg = $greet . "\n" . $menu;
    sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
}

// Handle Contact/Support menu button click
elseif ($menuId === 'supp') {
    $name = trim((string)($user['fname'] ?? '') . ' ' . (string)($user['lname'] ?? ''));
    
    $msg  = "👋 Hi there! *{$name}*\n\n";
    $msg .= "Welcome to *9jasubplug Customer Support* 🎉\n\n";
    $msg .= "For any inquiries or assistance, please choose an option below:\n\n";
    $msg .= "📱 *WhatsApp Support:*\nwa.me/2348130405344\n\n";
    $msg .= "*𝕏* *(Twitter):*\nhttps://x.com/join9jasubplug\n\n";
    $msg .= "📲 *App Support:*\nhttps://9jasubplug.com.ng\n\n";
    $msg .= "🕑 Our support team is available *24/7* to assist you.\n\n";
    $msg .= "🙏 Thank you for choosing *9jasubplug*! 💙\n\n";
    $msg .= "ℹ️ *Note:* Reply with #️⃣ or type *Menu* to go back to the main menu.";

    // Include buttons: URL and Reply
    $buttons = [
        
        [
            "type" => "reply",
            "id" => "main_menu",
            "title" => "📋 Main Menu"
        ]
    ];

    sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID, 'buttons', null, $buttons);
}




elseif ($menuId === 'help') {
    $helpText = "❓ *Help Guide*\n\n" .
                "Here’s how to interact with this bot:\n\n" .
                "*#* — Cancel current session\n" .
                "*skip* — Skip optional inputs\n" .
                "*Menu* — Open the main menu or list options";

    $buttons = [
        
        [
            "type" => "reply",
            "id" => "main_menu",
            "title" => "📋 Main Menu"
        ]
    ];

    sendReply(
        $from,
        $helpText,
        $WHATSAPP_TOKEN,
        $PHONE_NUMBER_ID,
        "buttons",
        null,
        $buttons
    );
}



	
	// WhatsApp Signup flow kickoff for unregistered users
	elseif ($text === 'signup') {
		$state = [ 'flow' => 'signup', 'step' => 'fname' ];
		save_session($from, $state);
		sendReply($from, "📝 Let's create your *9jasubplug* account.\n\nWhat's your First Name?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	} 
	
	
	
	
	
	// Buy Data flow
	elseif ($text === 'a') {
		$state = [ 'flow' => 'data', 'step' => 'network' ];
		save_session($from, $state);
		sendReply($from, "📶 You selected *Buy Data*.\n\nSelect network:\n*1.* MTN\n*2.* AIRTEL\n*3.* GLO\n*4.* 9MOBILE\n\nReply with the number.\nType *cancel* to abort.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Buy Airtime flow
	elseif ($text === 'b') {
		$state = [ 'flow' => 'airtime', 'step' => 'network' ];
		save_session($from, $state);
		sendReply($from, "💳 You selected *Buy Airtime*.\n\nSelect network:\n*1.* MTN\n*2.* AIRTEL\n*3.* GLO\n*4.* 9MOBILE\n\nReply with the number.\nType *cancel* to abort.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Cable TV flow
	elseif ($text === 'j') {
		$state = [ 'flow' => 'cable', 'step' => 'type' ];
		save_session($from, $state);
		sendReply($from, "📺 You selected *Cable TV*.\n\nSelect cable provider:\n*1.* DSTV\n*2.* GOTV\n*3.* STARTIME\n\nReply with the number.\nType *cancel* to abort.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Betting flow
	elseif ($text === 'k') {
		$state = [ 'flow' => 'betting', 'step' => 'provider' ];
		save_session($from, $state);
		
		// Get betting providers from database
		$providers = get_betting_providers($conn);
		if (empty($providers)) {
			sendReply($from, "❌ No betting providers available at the moment. Please try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			return;
		}
		
		// Build provider list dynamically
		$providerList = "🎯 You selected *Fund Betting*.\n\nSelect betting provider:\n";
		$providerMap = [];
		foreach ($providers as $index => $provider) {
			$number = $index + 1;
			$providerList .= "*{$number}.* {$provider['provider']}\n";
			$providerMap[$number] = $provider['provider'];
		}
		$providerList .= "\nReply with the number.\nType *cancel* to abort.";
		
		// Store provider map in session for validation
		$state['provider_map'] = $providerMap;
		save_session($from, $state);
		
		sendReply($from, $providerList, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Betting flow steps
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'betting') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		
		if ($step === 'provider') {
			// Get provider map from session
			$providerMap = $session['provider_map'] ?? [];
			
			if (empty($providerMap) || !isset($providerMap[$text])) {
				// Rebuild provider list for error message
				$providers = get_betting_providers($conn);
				$providerList = "❌ Invalid selection.\n\nSelect betting provider:\n";
				foreach ($providers as $index => $provider) {
					$number = $index + 1;
					$providerList .= "*{$number}.* {$provider['provider']}\n";
				}
				sendReply($from, $providerList, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			$session['provider'] = $providerMap[$text];
			$session['step'] = 'betting_no';
			save_session($from, $session);
			sendReply($from, "🎯 Provider: *{$session['provider']}*\n\nEnter your *Betting ID* (minimum 8 digits):", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			
		} elseif ($step === 'betting_no') {
			$bettingNo = preg_replace('/[^0-9]/', '', $text);
			if (strlen($bettingNo) < 8) {
				sendReply($from, "❌ Betting ID must be at least 8 digits. Try again:", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			$session['betting_no'] = $bettingNo;
			$session['step'] = 'verify';
			save_session($from, $session);
			sendReply($from, "🔍 Verifying betting ID... Please wait.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			
			// Verify betting ID
			$providerId = get_betting_provider_id($conn, $session['provider']);
			if (!$providerId) {
				clear_session($from);
				sendReply($from, "⚠️ Invalid betting provider. Type *K* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			$verifyBetting = verify_betting_id($conn, $providerId, $bettingNo);
			if (!$verifyBetting || ($verifyBetting['status'] ?? false) === false) {
				clear_session($from);
				sendReply($from, "❌ " . ($verifyBetting['msg'] ?? 'Betting ID verification failed. Please check and try again.'), $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			$session['betting_name'] = $verifyBetting['name'] ?? 'Verified Customer';
			$session['step'] = 'amount';
			save_session($from, $session);
			sendReply($from, "✅ Betting ID verified: *{$session['betting_name']}*\n\n🎯 *Betting Funding*\n\nProvider: *{$session['provider']}*\nBetting ID: *{$bettingNo}*\n\nEnter *amount* to fund (minimum ₦100):", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			
		} elseif ($step === 'amount') {
			$amount = (int)$text;
			if ($amount < 100) {
				sendReply($from, "❌ Amount must be at least ₦100. Try again:", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			// Calculate charges
			$charges = Control::getCharges($conn, 'Betting');
			$level = $user['level'] ?? 'subscriber';
			
			// If getCharges is not working properly, let's manually get the charges
			if (!isset($charges[$level])) {
				$sql = "SELECT subscriber, agent FROM charges WHERE service = 'BETTING' AND status = 'On'";
				$stmt = $conn->prepare($sql);
				$stmt->execute();
				$result = $stmt->get_result();
				if ($row = $result->fetch_assoc()) {
					$charges = [
						'subscriber' => (int)$row['subscriber'],
						'agent' => (int)$row['agent']
					];
				} else {
					$charges = [
						'subscriber' => 0,
						'agent' => 0
					];
				}
			}
			
			$fee = (int)($charges[$level] ?? 0);
			$totalAmount = $amount + $fee;
			
			$session['amount'] = $amount;
			$session['fee'] = $fee;
			$session['total_amount'] = $totalAmount;
			$session['step'] = 'pin';
			save_session($from, $session);
			
			sendReply($from, "🎯 *Betting Funding Summary*\n\nProvider: *{$session['provider']}*\nBetting ID: *{$session['betting_no']}*\nName: *{$session['betting_name']}*\nAmount: *₦" . number_format($amount, 2) . "*\nService Charge: *₦" . number_format($fee, 2) . "*\n\n💰 *Total Amount to Pay: ₦" . number_format($totalAmount, 2) . "*\n\n🔐 Enter your *4-digit PIN* to confirm:\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) {
				sendReply($from, "❌ PIN must be at least 4 digits. Try again:", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			
			try {
				// Validate account & pin using proper phone lookup
				$usrRow = find_user_by_phone($conn, $from);
				if (!$usrRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($usrRow['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($usrRow['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $usrRow['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN. Type *K* to try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$providerId = get_betting_provider_id($conn, $session['provider']);
				if (!$providerId) { clear_session($from); sendReply($from, "⚠️ Invalid betting provider. Type *K* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$amount = (float)($session['total_amount'] ?? $session['amount']);
				$check = Control::checkBalance($conn, $usrRow['unique_id'], $amount);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			
				
				return; }

				$reference = Control::generateId('BT', 10);
				$bettingAmount = (float)($session['amount']); // API uses betting amount
				$fundBetting = Api::fundBetting($conn, $providerId, $session['betting_no'], $bettingAmount, $reference);
			
				    
				    
				  
				    if ($fundBetting && ($fundBetting['status'] ?? false) === false) {
  
					// Telegram notify - betting failure
					try { sendTelegramNotification("❌ BETTING FUNDING FAILED\nUser: {$user['phone']}\nProvider: {$session['provider']}\nBetting ID: {$session['betting_no']}\nAmount: ₦" . number_format($bettingAmount) . "\nRef: {$reference}\nError: " . ($fundBetting['msg'] ?? 'Unknown error')); } catch (Exception $e) {}
					
					clear_session($from);
					sendReply($from, $fundBetting['msg'] ?? 'Betting funding failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}
				
				// Update balance
				$updateBalance = Control::updateBalance($conn, $usrRow['unique_id'], 'debit', $amount);
				if (!$updateBalance || ($updateBalance['status'] ?? false) === false) {
					clear_session($from);
					sendReply($from, "❌ Error updating balance. Please contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}
				
				// Insert transaction
				$description = "Bet funding of NGN " . number_format($bettingAmount) . " for {$session['betting_no']}({$session['provider']})";
				$insertTransaction = Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Betting', $session['betting_no'], $session['provider'], 'success', $usrRow['bal'], $usrRow['bal'] - $amount, $amount, $session['betting_name'], $description, date('D d-M-Y h:i a'));
				
				if (!$insertTransaction || ($insertTransaction['status'] ?? false) === false) {
					error_log('Betting transaction insert failed: ' . ($insertTransaction['msg'] ?? 'Unknown error'));
				}
				
				// Telegram notify - betting success
				try { sendTelegramNotification("✅ BETTING FUNDING SUCCESS\nUser: {$user['phone']}\nProvider: {$session['provider']}\nBetting ID: {$session['betting_no']}\nAmount: ₦" . number_format($bettingAmount) . "\nRef: {$reference}"); } catch (Exception $e) {}
				
				clear_session($from);
				
				sendReply($from, "✅ Betting funding successful!\n\n🎯 *Betting Details*\n\nProvider: *{$session['provider']}*\nBetting ID: *{$session['betting_no']}*\nName: *{$session['betting_name']}*\nAmount: *₦" . number_format($bettingAmount, 2) . "*\nService Charge: *₦" . number_format($session['fee'], 2) . "*\nTotal Paid: *₦" . number_format($amount, 2) . "*\nReference: *{$reference}*\n\n🎉 Your betting account has been funded successfully!", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				
				// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
				
			} catch (Exception $e) {
				clear_session($from);
				log_to_file('wa_betting.log', 'Exception: ' . $e->getMessage());
				sendReply($from, "⚠️ Error processing betting funding. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Data flow steps
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'data') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'network') {
			$network = map_network_input($text);
			if (!$network) {
				sendReply($from, "❌ Invalid selection. Reply 1 for MTN, 2 for AIRTEL, 3 for GLO, 4 for 9MOBILE.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$types = get_data_types($conn, $network);
				if (empty($types)) { clear_session($from); sendReply($from, "⚠️ No data types available for {$network}.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$session['network'] = $network;
				$session['types'] = $types;
				$session['step'] = 'type';
				save_session($from, $session);
				// Build numbered types list
				$msg = "📦 Select Data Type for {$network}:\n\n";
				foreach ($types as $i => $t) { $n = $i+1; $msg .= "*{$n}.* {$t}\n"; }
				$msg .= "\nReply with the number (e.g., 1).";
				sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'type') {
			$index = intval($text) - 1;
			$types = $session['types'] ?? [];
			if ($index < 0 || $index >= count($types)) { sendReply($from, "Please select a valid type number (1-" . count($types) . ").", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$selectedType = $types[$index];
				$plans = get_data_plans_for_type($conn, $session['network'], $selectedType);
				if (empty($plans)) { sendReply($from, "⚠️ No plans found for {$selectedType}. Pick another type.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$session['selected_type'] = $selectedType;
				$session['plans'] = $plans;
				$session['step'] = 'plan';
				save_session($from, $session);
				$msg = "📝 Select Plan for {$selectedType}:\n\n";
				foreach ($plans as $i => $p) {
					$n = $i+1;
					$msg .= "*{$n}.* {$p['plan']} - ₦" . number_format($p['amount']) . " (" . $p['validity'] . ")\n";
				}
				$msg .= "\nReply with the number (e.g., 1).";
				sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'plan') {
			$index = intval($text) - 1;
			$plans = $session['plans'] ?? [];
			if ($index < 0 || $index >= count($plans)) { sendReply($from, "Please select a valid plan number (1-" . count($plans) . ").", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$session['selected_plan'] = $plans[$index];
				$session['step'] = 'phone';
				save_session($from, $session);
				sendReply($from, "📱 Enter the recipient *phone number* (11 digits).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'phone') {
			if (!is_valid_phone($text)) { sendReply($from, "❌ Invalid phone number. Provide a valid 11-digit NG number.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$digits = preg_replace('/[^0-9]/', '', $text);
				if (!phone_matches_network($digits, $session['network'])) { sendReply($from, "❌ The number does not match {$session['network']} prefix. Please enter a valid {$session['network']} number.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$session['phone'] = $digits;
				$session['step'] = 'pin';
				save_session($from, $session);
				$p = $session['selected_plan'];
				sendReply($from, "🔐 Enter your *4-digit PIN* to buy {$p['plan']} for ₦" . number_format($p['amount'], 2) . ".\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) { sendReply($from, "❌ PIN must be at least 4 digits. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
			try {
				// Validate account & pin
				$usrStmt = $conn->prepare("SELECT unique_id, status, bal FROM regtable WHERE phone = ? LIMIT 1");
				$usrStmt->bind_param('s', $user['phone']);
				$usrStmt->execute();
				$usrRes = $usrStmt->get_result();
				$usrRow = $usrRes->fetch_assoc();
				$usrStmt->close();
				if (!$usrRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($usrRow['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($usrRow['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $usrRow['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN. Type *A* to try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$networkId = get_airtime_network_id($conn, $session['network']);
				if (!$networkId) { clear_session($from); sendReply($from, "⚠️ Invalid network. Type *A* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$amount = (float)($session['selected_plan']['amount']);
				$check = Control::checkBalance($conn, $usrRow['unique_id'], $amount);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 	// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			
				
				return; }

				$reference = Control::generateId('Ref', 20);
				$dataType = $session['selected_type'];
				$dataPlan = $session['selected_plan']['id'];
				$buyData = Api::buyData($conn, $networkId, $dataType, $dataPlan, $session['phone'], $amount, $reference);
				if (!$buyData || ($buyData['status'] ?? false) === false) {
					$desc = "Failed data purchase Of {$session['selected_plan']['plan']} for {$session['phone']} for amount of NGN " . number_format($amount);
					Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Data', $session['phone'], $session['network'], 'FAILED', $usrRow['bal'], $usrRow['bal'], $amount, isset($buyData['api_response']) ? json_encode($buyData['api_response']) : '', $desc, date('D d-M-Y h:i a'));
					// Telegram notify - data failure
					try { sendTelegramNotification("❌ Data FAILED\nUser: {$user['phone']}\nNetwork: {$session['network']}\nPlan: {$session['selected_plan']['plan']}\nPhone: {$session['phone']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}
					clear_session($from); sendReply($from, $buyData['msg'] ?? 'Data purchase failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return;
				}

				$upd = Control::updateBalance($conn, $usrRow['unique_id'], 'debit', $amount);
				if (!$upd || ($upd['status'] ?? false) === false) {
					$desc = "Failed data purchase Of {$session['selected_plan']['plan']} for {$session['phone']} for amount of NGN " . number_format($amount) . " - Balance update failed";
					Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Data', $session['phone'], $session['network'], 'FAILED', $usrRow['bal'], $usrRow['bal'], $amount, isset($buyData['api_response']) ? json_encode($buyData['api_response']) : '', $desc, date('D d-M-Y h:i a'));
					// Telegram notify - data failure on debit
					try { sendTelegramNotification("❌ Data FAILED (debit)\nUser: {$user['phone']}\nNetwork: {$session['network']}\nPlan: {$session['selected_plan']['plan']}\nPhone: {$session['phone']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}
					clear_session($from); sendReply($from, 'Error updating balance. Please contact support.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return;
				}

				$desc = "Data purchase Of {$session['selected_plan']['plan']} for {$session['phone']} for amount of NGN " . number_format($amount);
				Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Data', $session['phone'], $session['network'], 'success', $usrRow['bal'], $usrRow['bal'] - $amount, $amount, isset($buyData['api_response']) ? json_encode($buyData['api_response']) : '', $desc, date('D d-M-Y h:i a'));

				// Telegram notify - data success
				try { sendTelegramNotification("✅ Data SUCCESS\nUser: {$user['phone']}\nNetwork: {$session['network']}\nPlan: {$session['selected_plan']['plan']}\nPhone: {$session['phone']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}

				clear_session($from);
				sendReply($from, "✅ Data purchase successful!\n\nNetwork: {$session['network']}\nPhone: {$session['phone']}\nPlan: {$session['selected_plan']['plan']}\nAmount: ₦" . number_format($amount, 2) . "\nReference: {$reference}", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
				
				// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);

			} catch (Exception $e) {
				clear_session($from);
				log_to_file('wa_data.log', 'Exception: ' . $e->getMessage());
				sendReply($from, "⚠️ Error processing data purchase. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'airtime') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'network') {
			$network = map_network_input($text);
			if (!$network) {
				sendReply($from, "❌ Invalid selection. Reply 1 for MTN, 2 for AIRTEL, 3 for GLO, 4 for 9MOBILE.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$session['network'] = $network;
				$session['step'] = 'phone';
				save_session($from, $session);
				sendReply($from, "📱 Enter the recipient *phone number* (11 digits).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'phone') {
			if (!is_valid_phone($text)) {
				sendReply($from, "❌ Invalid phone number. Provide a valid 11-digit NG number.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$digits = preg_replace('/[^0-9]/', '', $text);
				if (!phone_matches_network($digits, $session['network'])) {
					sendReply($from, "❌ The number does not match {$session['network']} prefix. Please enter a valid {$session['network']} number.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}
				$session['phone'] = $digits;
				$session['step'] = 'amount';
				save_session($from, $session);
				sendReply($from, "💰 Enter the *amount* (₦50 - ₦100000).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'amount') {
			if (!is_valid_amount($text)) {
				sendReply($from, "❌ Invalid amount. Enter a number between 50 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$session['amount'] = intval($text, 10);
				$session['step'] = 'pin';
				save_session($from, $session);
				sendReply($from, "🔐 Enter your *4-digit PIN* to confirm.\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) {
				sendReply($from, "❌ PIN must be at least 4 digits. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				return;
			}
			try {
				// Validate account & pin
				$usrStmt = $conn->prepare("SELECT unique_id, status, bal FROM regtable WHERE phone = ? LIMIT 1");
				$usrStmt->bind_param('s', $user['phone']);
				$usrStmt->execute();
				$usrRes = $usrStmt->get_result();
				$usrRow = $usrRes->fetch_assoc();
				$usrStmt->close();
				if (!$usrRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($usrRow['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($usrRow['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $usrRow['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN. Type *B* to try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$networkId = get_airtime_network_id($conn, $session['network']);
				if (!$networkId) { clear_session($from); sendReply($from, "⚠️ Invalid network. Type *B* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$check = Control::checkBalance($conn, $usrRow['unique_id'], $session['amount']);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);  
				// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
				
				
				return; }

				$reference = Control::generateId('Ref', 20);
				$buy = Api::buyAirtime($conn, $networkId, $session['phone'], $session['amount'], $reference);
				if (!$buy || ($buy['status'] ?? false) === false) { 
					// Telegram notify - airtime failure
					try { sendTelegramNotification("❌ Airtime FAILED\nUser: {$user['phone']}\nNetwork: {$session['network']}\nPhone: {$session['phone']}\nAmount: ₦" . number_format($session['amount']) . "\nRef: {$reference}"); } catch (Exception $e) {}
					clear_session($from); sendReply($from, $buy['msg'] ?? 'Airtime purchase failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; 
				}

				$discRow = Control::fetchDiscount($conn, 'Airtime');
				$percent = $discRow['discount'] ?? 0;
				$discountAmount = Control::calculateDiscount($percent, $session['amount']);
				$update = Control::updateBalance($conn, $usrRow['unique_id'], 'debit', $discountAmount);
				if (!$update || ($update['status'] ?? false) === false) { clear_session($from); sendReply($from, 'Error updating balance. Contact support.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$description = 'Airtime purchase of ' . number_format($session['amount']) . ' for ' . $session['phone'] . ' at discount of ' . $percent . '(' . $discountAmount . ')';
				Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Airtime', $session['phone'], $session['network'], 'success', $usrRow['bal'], $usrRow['bal'] - $session['amount'], $discountAmount, '', $description, date('D d-M-Y h:i a'));

				// Telegram notify - airtime success
				try { sendTelegramNotification("✅ Airtime SUCCESS\nUser: {$user['phone']}\nNetwork: {$session['network']}\nPhone: {$session['phone']}\nAmount: ₦" . number_format($session['amount']) . "\nRef: {$reference}"); } catch (Exception $e) {}

				$amtFmt = number_format($session['amount'], 2);
				clear_session($from);
				sendReply($from, "✅ Airtime purchase successful!\n\nNetwork: {$session['network']}\nPhone: {$session['phone']}\nAmount: ₦{$amtFmt}\nReference: {$reference}", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
				
				// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
				
			} catch (Exception $e) {
				clear_session($from);
				log_to_file('wa_airtime.log', 'Exception: ' . $e->getMessage());
				sendReply($from, "⚠️ Error processing purchase. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Cable TV flow steps
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'cable') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'type') {
			$cableType = map_cable_input($text);
			if (!$cableType) {
				sendReply($from, "❌ Invalid selection. Reply 1 for DSTV, 2 for GOTV, 3 for STARTIME.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$plans = get_cable_plans($conn, $cableType);
				if (empty($plans)) { 
					clear_session($from); 
					sendReply($from, "⚠️ No cable plans available for {$cableType}.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
					return; 
				}
				$session['cable_type'] = $cableType;
				$session['plans'] = $plans;
				$session['step'] = 'plan';
				save_session($from, $session);
				// Build numbered plans list
				$msg = "📺 Select Cable Plan for {$cableType}:\n\n";
				foreach ($plans as $i => $p) { 
					$n = $i+1; 
					$msg .= "*{$n}.* {$p['name']} - ₦" . number_format($p['amount']) . " ({$p['validity']})\n"; 
				}
				$msg .= "\nReply with the number (e.g., 1).";
				sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'plan') {
			$index = intval($text) - 1;
			$plans = $session['plans'] ?? [];
			if ($index < 0 || $index >= count($plans)) { 
				sendReply($from, "Please select a valid plan number (1-" . count($plans) . ").", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
			} else {
				$session['selected_plan'] = $plans[$index];
				$session['step'] = 'iuc';
				save_session($from, $session);
				
				// Calculate amount with charges
				$charges = Control::getCharges($conn, 'Cable_Tv');
				$level = $user['level'] ?? 'subscriber';
				
				// If getCharges is not working properly, let's manually get the charges
				if (!isset($charges[$level])) {
					$sql = "SELECT subscriber, agent FROM charges WHERE service = 'CABLE_TV' AND status = 'On'";
					$stmt = $conn->prepare($sql);
					$stmt->execute();
					$result = $stmt->get_result();
					if ($row = $result->fetch_assoc()) {
						$charges = [
							'subscriber' => (int)$row['subscriber'],
							'agent' => (int)$row['agent']
						];
					} else {
						$charges = [
							'subscriber' => 0,
							'agent' => 0
						];
					}
				}
				
				$fee = (int)($charges[$level] ?? 0);
				$amountToPay = $plans[$index]['amount'] + $fee;
				
				$session['amount_to_pay'] = $amountToPay;
				$session['fee'] = $fee;
				save_session($from, $session);
				
				sendReply($from, "📺 *Cable TV Plan Selected*\n\nProvider: *{$session['cable_type']}*\nPlan: *{$plans[$index]['name']}*\nPlan Amount: *₦" . number_format($plans[$index]['amount'], 2) . "*\nService Charge: *₦" . number_format($fee, 2) . "*\n\n💰 *Total Amount to Pay: ₦" . number_format($amountToPay, 2) . "*\n\nEnter your *IUC Number* (5-15 digits):", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'iuc') {
			$iuc = preg_replace('/[^0-9]/', '', $text);
			if (strlen($iuc) < 5 || strlen($iuc) > 15) { 
				sendReply($from, "❌ Invalid IUC number. Enter 5-15 digits.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
			} else {
				$session['iuc_number'] = $iuc;
				$session['step'] = 'verify';
				save_session($from, $session);
				sendReply($from, "🔍 Verifying IUC number... Please wait.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				
				// Verify IUC number using the same method as cable.php
				$cableTypeId = get_cable_provider_id($conn, $session['cable_type']);
				if (!$cableTypeId) {
					clear_session($from);
					sendReply($from, "⚠️ Invalid cable provider. Type *J* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}
				
				// Use the same verification method as cable.php
				$verifyCable = verify_cable_iuc($conn, $cableTypeId, $iuc);
				if (!$verifyCable || ($verifyCable['status'] ?? false) === false) {
					clear_session($from);
					sendReply($from, "❌ " . ($verifyCable['msg'] ?? 'IUC number verification failed. Please check and try again.'), $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}
				
				$session['iuc_name'] = $verifyCable['name'] ?? 'Verified Customer';
				$session['step'] = 'pin';
				save_session($from, $session);
				$p = $session['selected_plan'];
				$customerName = $session['iuc_name'];
				$amountToPay = $session['amount_to_pay'] ?? $p['amount'];
				$fee = $session['fee'] ?? 0;
				sendReply($from, "✅ IUC verified: *{$customerName}*\n\n📺 *Cable TV Purchase*\n\nProvider: *{$session['cable_type']}*\nPlan: *{$p['name']}*\nPlan Amount: *₦" . number_format($p['amount'], 2) . "*\nService Charge: *₦" . number_format($fee, 2) . "*\n\n💰 *Total Amount to Pay: ₦" . number_format($amountToPay, 2) . "*\n\n🔐 Enter your *4-digit PIN* to confirm:\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) { 
				sendReply($from, "❌ PIN must be at least 4 digits. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
				return; 
			}
			try {
				// Validate account & pin
				$usrStmt = $conn->prepare("SELECT unique_id, status, bal FROM regtable WHERE phone = ? LIMIT 1");
				$usrStmt->bind_param('s', $user['phone']);
				$usrStmt->execute();
				$usrRes = $usrStmt->get_result();
				$usrRow = $usrRes->fetch_assoc();
				$usrStmt->close();
				if (!$usrRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($usrRow['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($usrRow['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $usrRow['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN. Type *J* to try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$cableTypeId = get_cable_provider_id($conn, $session['cable_type']);
				if (!$cableTypeId) { clear_session($from); sendReply($from, "⚠️ Invalid cable provider. Type *J* to restart.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$amount = (float)($session['amount_to_pay'] ?? $session['selected_plan']['amount']);
				$check = Control::checkBalance($conn, $usrRow['unique_id'], $amount);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
					// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			
				return; }

				$reference = Control::generateId('CBL', 20);
				$cablePlan = $session['selected_plan']['service_id'];
				$planAmount = (float)($session['selected_plan']['amount']); // API uses plan amount
				$buyCable = Api::buyCable($conn, $cableTypeId, $session['iuc_number'], $cablePlan, $planAmount, $reference);
				if (!$buyCable || ($buyCable['status'] ?? false) === false) {
					$desc = "Failed cable TV purchase Of {$session['selected_plan']['name']} for {$session['iuc_number']} for amount of NGN " . number_format($amount);
					Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Cable Tv', $session['iuc_number'], $session['cable_type'], 'FAILED', $usrRow['bal'], $usrRow['bal'], $amount, isset($buyCable['api_response']) ? json_encode($buyCable['api_response']) : '', $desc, date('D d-M-Y h:i a'));
					// Telegram notify - cable failure
					try { sendTelegramNotification("❌ Cable TV FAILED\nUser: {$user['phone']}\nProvider: {$session['cable_type']}\nPlan: {$session['selected_plan']['name']}\nIUC: {$session['iuc_number']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}
					clear_session($from); sendReply($from, $buyCable['msg'] ?? 'Cable TV purchase failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return;
				}

				$upd = Control::updateBalance($conn, $usrRow['unique_id'], 'debit', $amount);
				if (!$upd || ($upd['status'] ?? false) === false) {
					$desc = "Failed cable TV purchase Of {$session['selected_plan']['name']} for {$session['iuc_number']} for amount of NGN " . number_format($amount) . " - Balance update failed";
					Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Cable Tv', $session['iuc_number'], $session['cable_type'], 'FAILED', $usrRow['bal'], $usrRow['bal'], $amount, isset($buyCable['api_response']) ? json_encode($buyCable['api_response']) : '', $desc, date('D d-M-Y h:i a'));
					// Telegram notify - cable failure on debit
					try { sendTelegramNotification("❌ Cable TV FAILED (debit)\nUser: {$user['phone']}\nProvider: {$session['cable_type']}\nPlan: {$session['selected_plan']['name']}\nIUC: {$session['iuc_number']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}
					clear_session($from); sendReply($from, 'Error updating balance. Please contact support.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return;
				}

				$desc = "Cable TV purchase Of {$session['selected_plan']['name']} for {$session['iuc_number']} for amount of NGN " . number_format($amount);
				Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Cable Tv', $session['iuc_number'], $session['cable_type'], 'success', $usrRow['bal'], $usrRow['bal'] - $amount, $amount, isset($buyCable['api_response']) ? json_encode($buyCable['api_response']) : '', $desc, date('D d-M-Y h:i a'));

				// Telegram notify - cable success
				$customerName = $session['iuc_name'] ?? 'Customer';
				try { sendTelegramNotification("✅ Cable TV SUCCESS\nUser: {$user['phone']}\nProvider: {$session['cable_type']}\nPlan: {$session['selected_plan']['name']}\nCustomer: {$customerName}\nIUC: {$session['iuc_number']}\nAmount: ₦" . number_format($amount) . "\nRef: {$reference}"); } catch (Exception $e) {}

				clear_session($from);
				$customerName = $session['iuc_name'] ?? 'Customer';
				$fee = $session['fee'] ?? 0;
				$planAmount = $session['selected_plan']['amount'];
				sendReply($from, "✅ Cable TV subscription successful!\n\nProvider: {$session['cable_type']}\nPlan: {$session['selected_plan']['name']}\nCustomer: {$customerName}\nIUC: {$session['iuc_number']}\nPlan Amount: ₦" . number_format($planAmount, 2) . "\nService Charge: ₦" . number_format($fee, 2) . "\nTotal Paid: ₦" . number_format($amount, 2) . "\nReference: {$reference}", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
				
			// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);	
				
			} catch (Exception $e) {
				clear_session($from);
				log_to_file('wa_cable.log', 'Exception: ' . $e->getMessage());
				sendReply($from, "⚠️ Error processing cable TV purchase. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Wallet Topup flow
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'topup') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'amount') {
			if (!is_valid_amount($text)) {
				sendReply($from, "❌ Invalid amount. Enter a number between 50 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$session['amount'] = intval($text, 10);
				// Fetch latest account details for this user
				try {
					$acct = $conn->prepare("SELECT acc_name, acc_no, bank_name, bank_code FROM account WHERE unique_id = ? ORDER BY id DESC");
					if ($acct) {
						$acct->bind_param('s', $user['unique_id']);
						if ($acct->execute()) {
							$res = $acct->get_result();
							$accounts = [];
							while ($row = $res->fetch_assoc()) { $accounts[] = $row; }
							if (!empty($accounts)) {
								$session['step'] = 'done';
								save_session($from, $session);
								$amt = number_format($session['amount']);
								$msg = "🏦 *Wallet Topup Instructions*\n\n" .
									"Amount: *₦{$amt}*\n\n" .
									"Send funds to any of the accounts below:\n\n";
								foreach ($accounts as $i => $a) {
									$msg .= "- " . $a['bank_name'] . ": *" . $a['acc_name'] . "* " . $a['acc_no'] . "\n\n";
								}
								$msg .= "\nTransfer will reflect automatically. Type *Menu or Hi* to see the menu.";
								sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
							} else {
								// Auto-generate a virtual account (prefer Palmpay, fallback to Paga)
								try {
									$fullName = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? ''));
									$email = fetch_user_email($conn, $user['unique_id']);
									$providers = ['100033', '100005']; // Palmpay, Paga
									$genSuccess = false;
									$gen = null;
									$selectedCode = '';
									foreach ($providers as $code) {
										$gen = generate_virtual_account($conn, $user['unique_id'], $fullName, $email, $user['phone'], $code);
										if (($gen['status'] ?? false) === true) { $genSuccess = true; $selectedCode = $code; break; }
									}
									if (!$genSuccess) {
										sendReply($from, $gen['msg'] ?? '⚠️ Unable to generate a virtual account right now. Please try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
									} else {
										// Save generated account
										$empty = '';
										$ins = $conn->prepare("INSERT INTO account (unique_id, email, acc_name, acc_no, bank_name, bank_code, reference, date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
										$bindDate = date('D d-M-Y h:i a');
										$accName = $gen['account_name'];
										$accNo = $gen['account_no'];
										$bankName = $gen['bank_name'];
										$bankCode = $selectedCode;
										$refVal = $empty;
										$uidVal = $user['unique_id'];
										$emailVal = $email;
										$ins->bind_param('ssssssss', $uidVal, $emailVal, $accName, $accNo, $bankName, $bankCode, $refVal, $bindDate);
										$ins->execute();
										$ins->close();

										// Fetch all and display
										$accRes = $conn->prepare("SELECT acc_name, acc_no, bank_name, bank_code FROM account WHERE unique_id = ? ORDER BY id DESC");
										$accRes->bind_param('s', $user['unique_id']);
										$accRes->execute();
										$r = $accRes->get_result();
										$accounts = [];
										while ($rw = $r->fetch_assoc()) { $accounts[] = $rw; }
										$accRes->close();
										$amt = number_format($session['amount'] ?? 0);
										$msg = "🏦 *Wallet Topup Instructions*\n\n" .
											"Amount: *₦{$amt}*\n\n" .
											"Send funds to any of the accounts below:\n";
										foreach ($accounts as $a) { $msg .= "- " . $a['bank_name'] . ": *" . $a['acc_name'] . "* (" . $a['acc_no'] . ")\n"; }
										$msg .= "\nTransfer will reflect automatically. Type *Menu or Hi* to see the menu.";
										sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
										$session['step'] = 'done';
										save_session($from, $session);
									}
								} catch (Exception $e) {
									sendReply($from, "⚠️ Service unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
								}
							}
						} else {
							sendReply($from, "⚠️ Unable to fetch account details right now.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
							log_to_file('wa_db.log', 'Account execute error: ' . $acct->error);
						}
						$acct->close();
					} else {
						sendReply($from, "⚠️ Service unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
						log_to_file('wa_db.log', 'Account prepare failed: ' . $conn->error);
					}
				} catch (Exception $e) {
					log_to_file('wa_db.log', 'Account exception: ' . $e->getMessage());
					sendReply($from, "⚠️ Error fetching account. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				}
			}
		}
	}
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'topup' && (get_session($from)['step'] ?? '') === 'gen_select') {
		$session = get_session($from);
		$choice = trim($text);
		$map = [ '1' => '100005', '2' => '100033' ]; // Paga, Palmpay
		if (!isset($map[$choice])) { sendReply($from, "Please reply 1 for Paga or 2 for Palmpay.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		else {
			try {
				$fullName = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? ''));
				$email = fetch_user_email($conn, $user['unique_id']);
				$code = $map[$choice];
				$gen = generate_virtual_account($conn, $user['unique_id'], $fullName, $email, $user['phone'], $code);
				if (($gen['status'] ?? false) !== true) { sendReply($from, $gen['msg'] ?? 'Generation failed. Try another provider.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				// Save account
				$empty = '';
				$ins = $conn->prepare("INSERT INTO account (unique_id, email, acc_name, acc_no, bank_name, bank_code, reference, date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
				$bindDate = date('D d-M-Y h:i a');
				$accName = $gen['account_name'];
				$accNo = $gen['account_no'];
				$bankName = $gen['bank_name'];
				$bankCode = $code;
				$refVal = $empty;
				$uidVal = $user['unique_id'];
				$emailVal = $email;
				$ins->bind_param('ssssssss', $uidVal, $emailVal, $accName, $accNo, $bankName, $bankCode, $refVal, $bindDate);
				$ins->execute();
				$ins->close();

				// Fetch all and display
				$accRes = $conn->prepare("SELECT acc_name, acc_no, bank_name, bank_code FROM account WHERE unique_id = ? ORDER BY id DESC");
				$accRes->bind_param('s', $user['unique_id']);
				$accRes->execute();
				$r = $accRes->get_result();
				$accounts = [];
				while ($rw = $r->fetch_assoc()) { $accounts[] = $rw; }
				$accRes->close();
				$amt = number_format($session['amount'] ?? 0);
				$msg = "🏦 *Wallet Topup Instructions*\n\n" .
					"Amount: *₦{$amt}*\n\n" .
					"Send funds to any of the accounts below:\n";
				foreach ($accounts as $a) { $msg .= "- " . $a['bank_name'] . ": *" . $a['acc_name'] . "* (" . $a['acc_no'] . ")\n"; }
				$msg .= "\nTransfer will reflect automatically. Type *Menu or Hi* to see the menu.";
				sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				$session['step'] = 'done';
				save_session($from, $session);
			} catch (Exception $e) {
				sendReply($from, "⚠️ Service unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Signup flow steps
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'signup') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'fname') {
			$fname = trim($text);
			if ($fname === '') { sendReply($from, "Please enter a valid first name.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else { $session['fname'] = ucfirst($fname); $session['step'] = 'lname'; save_session($from, $session); sendReply($from, "Great! What's your Last Name?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		} elseif ($step === 'lname') {
			$lname = trim($text);
			if ($lname === '') { sendReply($from, "Please enter a valid last name.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else { $session['lname'] = ucfirst($lname); $session['step'] = 'email'; save_session($from, $session); sendReply($from, "What is your Email?", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		} elseif ($step === 'email') {
			$email = trim($text);
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { sendReply($from, "❌ Invalid email. Please enter a valid email address.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else { $session['email'] = $email; $session['step'] = 'pin'; save_session($from, $session); sendReply($from, "🔐 Create a 4-digit PIN (numbers only *Zero not allowed* ).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) { sendReply($from, "❌ PIN must be at least 4 digits.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else { $session['pin'] = $pin; $session['step'] = 'password'; save_session($from, $session); sendReply($from, "🔒 Create a password (min 8 characters e.g Faridah1@).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		} elseif ($step === 'password') {
			$pwd = trim($text);
			if (strlen($pwd) < 8) { sendReply($from, "❌ Password too short. Enter at least 8 characters.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else { $session['password'] = $pwd; $session['step'] = 'referral'; save_session($from, $session); sendReply($from, "Do you have a Referral ID? If yes, enter it. Otherwise, type *-* or *skip* or * to skip.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
		} elseif ($step === 'referral') {
			$ref = trim($text);
			$session['referral'] = (in_array(strtolower($ref), ['-','skip','*'], true) ? '' : $ref);
			$session['step'] = 'promo';
			save_session($from, $session);
			sendReply($from, "Enter Promo Code (optional). Type - or *skip* or * to skip.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		} elseif ($step === 'promo') {
			$promo = trim($text);
			$session['promo'] = (in_array(strtolower(trim($promo)), ['-','skip','*'], true) ? '' : strtoupper(trim($promo)));
			// Attempt signup
			try {
				$site = Control::site($conn);
				$check = Control::siteService($conn, 'SIGNUP');
				if (($check['status'] ?? false) !== true) { clear_session($from); sendReply($from, $check['msg'] ?? 'Signup temporarily unavailable.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$fname = $session['fname'];
				$lname = $session['lname'];
				$email = $session['email'];
				$pin = $session['pin'];
				$password = $session['password'];
				$phone = $localPhone; // use WhatsApp local phone as account phone
				$user_id = '9SP' . substr(str_shuffle('1234567890ABCDEFGHIJKLMNOPQRSTUVWXYZA4G5H8H5J9M4N6V1GJBL'), 0, 7);
				$api_key = substr(str_shuffle('1234567890AaBbCcDdEeFfGgHhIiJjKkLlMmNnOoPpQqRrSsTtUuVvWwXxYyZzA4G5H8H5J9M4N6V1GJBL6hK7MO'), 0, 60);
				$ip = $_SERVER['REMOTE_ADDR'] ?? '';
				$insert = Control::insertSignup(
					$conn,
					$user_id,
					$email,
					$phone,
					$fname,
					$lname,
					'', '', '', '',
					$password,
					$site['register_bonus'] ?? 0,
					$pin,
					$api_key,
					'avatar.png',
					'Off',
					'Off', 
					'subscriber',
					'VERIFIED',
					date('D, d-M-Y h:i:s a'),
					$ip
				);
				$res = is_string($insert) ? json_decode($insert, true) : $insert;
				if (!$res || ($res['status'] ?? false) === false) { clear_session($from); sendReply($from, $res['msg'] ?? 'Signup failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				// Post-registration: insert verification record
				Control::insertVerification($conn, $user_id);
				// Referral (no instant bonus)
				if (!empty($session['referral'])) {
					$check_r = Control::fetchDetail($conn, $session['referral']);
					if (($check_r['status'] ?? false) === true) {
						Control::insertReferral($conn, $check_r['unique_id'], $user_id, ($site['referral_bonus'] ?? 0), date('D d-M-Y h:i:s a'));
					}
				}
				
				
				
				/*// Promo code redeem if valid format
				if (!empty($session['promo']) && preg_match('/^[A-Z0-9]{3,20}$/', $session['promo'])) {
					// Direct redeem function exists in signup.php; replicate minimal effect via balance credit would require duplication. Skipping here to avoid inconsistency.
				}
				*/
				
				// Check if a promo code was provided
        if (!empty($_POST["promo_code"])) {
            $promo_code = strtoupper(trim($_POST["promo_code"]));
            
            // Validate promo code format
            if (preg_match('/^[A-Z0-9]{3,20}$/', $promo_code)) {
                // Try to redeem the promo code using a direct function call
                $promo_result = redeemPromoCodeDirect($conn, $promo_code, $user_id);
                
                if ($promo_result['status']) {
                    // Update the success message to include promo code bonus
                    $insert["msg"] .= " + Promo code bonus: ₦" . number_format($promo_result['amount'], 2);
                }
            }
        }
        

				clear_session($from);
				// Telegram notification for new user
				try {
					$message = "New WhatsApp signup:\nName: {$fname} {$lname}\nPhone: {$phone}\nEmail: {$email}";
					sendTelegramNotification($message);
				} catch (Exception $e) {}
				$greet = getEnhancedGreeting($fname . ' ' . $lname);
				sendReply($from, "✅ Account created successfully!\n\nEmail: {$email}\nPhone: {$phone}\n{$greet}\n\n👉 Please visit the website or app to complete your profile and KYC.\n• App: https://play.google.com/store/apps/details?id=com.app.njasubplug\n• Website: https://www.9jasubplug.com.ng", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
				
				
				
			} catch (Exception $e) {
				clear_session($from);
				sendReply($from, "⚠️ Error creating account. Please try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	} 
	
	
	
	
 elseif ($text === 'm' || $text === '' || $text === '') {
    try {
        $stmtBal = $conn->prepare("SELECT unique_id FROM regtable WHERE phone = ? LIMIT 1");
        if ($stmtBal) {
            $stmtBal->bind_param('s', $user['phone']);
            if ($stmtBal->execute()) {
                $resBal = $stmtBal->get_result();
                $rowBal = $resBal->fetch_assoc();
                $uniqueId = $rowBal['unique_id'] ?? '';

                $msg = "📋 *Transaction History*\n\n";

                if ($uniqueId) {
                    $txStmt = $conn->prepare("SELECT type, amount, status, created_at, reference, old_bal, new_bal 
                                               FROM transaction 
                                               WHERE unique_id = ? 
                                               ORDER BY created_at DESC 
                                               LIMIT 10");
                    if ($txStmt) {
                        $txStmt->bind_param('s', $uniqueId);
                        if ($txStmt->execute()) {
                            $txRes = $txStmt->get_result();
                            if ($txRes->num_rows > 0) {
                                $count = 1;
                                while ($tx = $txRes->fetch_assoc()) {
                                    $txType   = ucfirst($tx['type'] ?? 'Transaction');
                                    $txAmount = number_format((float)($tx['amount'] ?? 0), 2);
                                    $txStatus = ucfirst($tx['status'] ?? 'Unknown');
                                    $txDate   = $tx['created_at'] ?? 'Unknown';
                                    $txRef    = $tx['reference'] ?? 'N/A';
                                    $oldBal   = number_format((float)($tx['old_bal'] ?? 0), 2);
                                    $newBal   = number_format((float)($tx['new_bal'] ?? 0), 2);

                                    // status icon
                                    $statusIcon = ($txStatus === 'Successful') ? "✅" : (($txStatus === 'Failed') ? "❌" : "⏳");

                                    $msg .= "🔹 *{$count}. {$txType}*\n";
                                    $msg .= "💰 Amount: ₦{$txAmount}\n";
                                    $msg .= "📌 Status: {$statusIcon} {$txStatus}\n";
                                    $msg .= "🆔 Ref: {$txRef}\n";
                                    $msg .= "📉 Old Bal: ₦{$oldBal}\n";
                                    $msg .= "📈 New Bal: ₦{$newBal}\n";
                                    $msg .= "📅 Date: {$txDate}\n\n";
                                    $count++;
                                }
                            } else {
                                $msg .= "⚠️ No transactions found.\n";
                            }
                        }
                        $txStmt->close();
                    }
                } else {
                    $msg .= "⚠️ Account not found.\n";
                }

                sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
            } else {
                sendReply($from, "⚠️ Unable to fetch transaction history. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
                log_to_file('wa_db.log', 'Tx history execute error: ' . $stmtBal->error);
            }
            $stmtBal->close();
        } else {
            sendReply($from, "⚠️ Transaction history service temporarily unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
            log_to_file('wa_db.log', 'Tx history prepare failed: ' . $conn->error);
        }
    } catch (Exception $e) {
        log_to_file('wa_db.log', 'Tx history exception: ' . $e->getMessage());
        sendReply($from, "⚠️ Error fetching transaction history. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
    }
}

	
	
	
elseif ($text === 'n' || $text === 'about flexy' || $text === 'about flexy 😎'  || $text === 'who are you') {
    try {
        $stmtBal = $conn->prepare("SELECT unique_id FROM regtable WHERE phone = ? LIMIT 1");
        if ($stmtBal) {
            $stmtBal->bind_param('s', $user['phone']);
            if ($stmtBal->execute()) {
                $resBal = $stmtBal->get_result();
                $rowBal = $resBal->fetch_assoc();
                $uniqueId = $rowBal['unique_id'] ?? '';

                // Flexy Bio Only with Buttons
                $messageText  = "🤖 *Flexy – 9jasubplug Assistant*\n";
                $messageText .= "🌐 9jasubplug.com.ng\n\n";
                $messageText .= "Hello! I'm *Flexy*, your smart assistant from 9jasubplug. ";
                $messageText .= "I help you check balances, view transactions, buy data, airtime, and much more 🚀.\n\n";
                $messageText .= "Choose an option below 👇";

                sendReply(
                    $from,
                    $messageText, // body text
                    $WHATSAPP_TOKEN,
                    $PHONE_NUMBER_ID,
                    "buttons",   // type = buttons
                    null,        // no media
                    [
                        ["id" => "main_menu", "title" => "📋 Main Menu"],
                                     ]
                );

            } else {
                sendReply($from, "⚠️ Unable to fetch assistant details right now. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
                log_to_file('wa_db.log', 'Flexy bio execute error: ' . $stmtBal->error);
            }
            $stmtBal->close();
        } else {
            sendReply($from, "⚠️ Assistant service temporarily unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
            log_to_file('wa_db.log', 'Flexy bio prepare failed: ' . $conn->error);
        }
    } catch (Exception $e) {
        log_to_file('wa_db.log', 'Flexy bio exception: ' . $e->getMessage());
        sendReply($from, "⚠️ Error fetching assistant bio. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
    }
}

	
	
	
elseif (
    $text === 'how far' || 
    $text === 'how are you' || 
    $text === 'flexy' || 
    $text === 'hey' || 
    $text === 'hy'
) {
    try {
        // sticker ID from your media upload
        $stickerId = "690551307381123"; // replace with your real media_id from upload_sticker.php

        // Send the sticker first
        sendReply(
            $from,
            "",
            $WHATSAPP_TOKEN,
            $PHONE_NUMBER_ID,
            "sticker",
            $stickerId
        );

        // Then send the friendly text
        $msg  = "👋 How can I help today boss?\n";
        $msg .= "😎 Sha you won buy *Data* or *Airtime*?\n\n";
        $msg .= "👉 Reply with *Menu* to see all options.";

        sendReply(
            $from,
            $msg,
            $WHATSAPP_TOKEN,
            $PHONE_NUMBER_ID
        );

    } catch (Exception $e) {
        log_to_file('wa_db.log', 'Sticker/text send exception: ' . $e->getMessage());
        sendReply($from, "⚠️ Oops! Couldn't respond right now. Try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
    }
}

	
	
	
	// Balance and Topup
	elseif ($text === 'c' || $text === 'balance' || $text === 'bal') {
		$name = trim((string)($user['fname'] ?? '') . ' ' . (string)($user['lname'] ?? ''));
		try {
			$stmtBal = $conn->prepare("SELECT bal, status, unique_id FROM regtable WHERE phone = ? LIMIT 1");
			if ($stmtBal) {
				$stmtBal->bind_param('s', $user['phone']);
				if ($stmtBal->execute()) {
					$resBal = $stmtBal->get_result();
					$rowBal = $resBal->fetch_assoc();
					$bal = isset($rowBal['bal']) ? (float)$rowBal['bal'] : 0;
					$status = $rowBal['status'] ?? 'Unknown';
					$uniqueId = $rowBal['unique_id'] ?? '';
					
					// Get last transaction info
					$lastTx = null;
					if ($uniqueId) {
						$txStmt = $conn->prepare("SELECT type, amount, status, created_at FROM transaction WHERE unique_id = ? ORDER BY created_at DESC LIMIT 1");
						if ($txStmt) {
							$txStmt->bind_param('s', $uniqueId);
							if ($txStmt->execute()) {
								$txRes = $txStmt->get_result();
								$lastTx = $txRes->fetch_assoc();
							}
							$txStmt->close();
						}
					}
					
					// Format balance with proper currency formatting
					$formattedBalance = number_format($bal, 2);
					
					// Create comprehensive balance message
					$msg = "🏦 *9jasubplug Wallet*\n\n";
					
					if ($name !== '') {
						$msg .= "👤 Account Holder: *{$name}*\n";
					}
					
					$msg .= "🆔 Account ID: `{$uniqueId}`\n";
					$msg .= "📊 Account Status: *" . ucfirst($status) . "*\n\n";
					$msg .= "💰 *Available Balance*\n";
					$msg .= "₦{$formattedBalance}\n\n";
					
					// Add last transaction info if available
					if ($lastTx) {
						$txType = ucfirst($lastTx['type'] ?? 'Transaction');
						$txAmount = number_format((float)($lastTx['amount'] ?? 0), 2);
						$txStatus = ucfirst($lastTx['status'] ?? 'Unknown');
						$txDate = $lastTx['created_at'] ?? 'Unknown';
						
						$msg .= "📋 *Last Transaction*\n";
						$msg .= "Type: {$txType}\n";
						$msg .= "Amount: ₦{$txAmount}\n";
						$msg .= "Status: {$txStatus}\n";
						$msg .= "Date: {$txDate}\n\n";
					}
					
					// Add helpful tips and quick actions
					$msg .= "💡 *Quick Actions*\n";
					$msg .= "*A* - Buy Data\n";
					$msg .= "*B* - Buy Airtime\n";
					$msg .= "*D* - Topup Wallet\n";
					$msg .= "*I* - Send Money\n\n";
					
					$msg .= "*Note:* Reply with *#* or *Menu* to go back to the main menu";
					
					sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				} else {
					sendReply($from, "⚠️ Unable to fetch balance right now. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					log_to_file('wa_db.log', 'Balance execute error: ' . $stmtBal->error);
				}
				$stmtBal->close();
			} else {
				sendReply($from, "⚠️ Balance service temporarily unavailable.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				log_to_file('wa_db.log', 'Balance prepare failed: ' . $conn->error);
			}
		} catch (Exception $e) {
			log_to_file('wa_db.log', 'Balance exception: ' . $e->getMessage());
			sendReply($from, "⚠️ Error checking balance. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		}
	} elseif ($text === 'd') {
		$state = [ 'flow' => 'topup', 'step' => 'amount' ];
		save_session($from, $state);
		sendReply($from, "🔄 You selected *Wallet Topup*.\n\nEnter the *amount* (₦50 - ₦100000).\n\nType *cancel* to abort.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Bank Transfer flow steps
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'bank_transfer') {
		$session = get_session($from);
		$step = $session['step'] ?? '';
		if ($step === 'bank') {
			$banks = $session['banks'] ?? [];
			$choice = trim($text);
			$selected = null;
			if (ctype_digit($choice)) {
				$idx = intval($choice) - 1;
				if ($idx >= 0 && $idx < count($banks)) { $selected = $banks[$idx]; }
			} else {
				foreach ($banks as $b) { if (stripos($b['bankName'], $choice) !== false) { $selected = $b; break; } }
			}
			if (!$selected) {
				sendReply($from, "❌ Bank not found. Reply with a number from the list or type bank name (e.g., Access).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				$session['bank'] = $selected;
				$session['step'] = 'account';
				save_session($from, $session);
				sendReply($from, "🔢 Enter the recipient account number (10 digits).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		} elseif ($step === 'account') {
			$acct = preg_replace('/[^0-9]/', '', $text);
			if (strlen($acct) !== 10) { sendReply($from, "❌ Invalid account number. Enter 10 digits.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$session['account_no'] = $acct;
				// Verify account name via server endpoint logic
				try {
					$code = $session['bank']['bankCode'];
					// Fast path: Special internal code 0505 indicates user-to-user by phone
					if ($code === '0505') {
						$usrRow = Control::fetchDetail($conn, '0' . $acct);
						if (!$usrRow || ($usrRow['status'] ?? false) === false) { sendReply($from, "❌ Unable to verify bank name.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
						$session['account_name'] = trim(($usrRow['fname'] ?? '') . ' ' . ($usrRow['lname'] ?? ''));
						$session['session_id'] = $usrRow['unique_id'] ?? '';
					} else {
						// Use same API route via Controller Api functions
						$api = Api::getServiceApi($conn, 'BANK_TRANSFER');
						$use = $api['name'] ?? '';
						if ($use === 'strowallet') {
							$verify = Api::verify_bank_name($conn, $code, $acct);
						} else {
							$verify = Api::verify_bank_name_two($conn, $code, $acct);
						}
						if (!$verify || ($verify['status'] ?? false) === false) { sendReply($from, $verify['msg'] ?? '❌ Unable to verify account name at the moment.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
						$session['account_name'] = $verify['account_name'] ?? '';
						$session['session_id'] = $verify['session_id'] ?? '';
					}
					save_session($from, $session);
					$bn = $session['bank']['bankName'];
					sendReply($from, "✅ Account verified: " . ($session['account_name'] ?? '') . "\nBank: {$bn}\n\n💰 Enter amount (₦100 - ₦100000).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				} catch (Exception $e) {
					sendReply($from, "⚠️ Verification error. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				}
				$session['step'] = 'amount';
				save_session($from, $session);
			}
		} elseif ($step === 'amount') {
			if (!is_valid_amount($text)) { sendReply($from, "❌ Invalid amount. Enter between 100 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$amt = intval($text, 10);
				if ($amt < 100 || $amt > 100000) { sendReply($from, "❌ Invalid amount. Enter between 100 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$session['amount'] = $amt;
				$session['step'] = 'narration';
				save_session($from, $session);
			sendReply(
             $from,
             "📝 Enter narration (optional). You can type *skip* to skip.",
              $WHATSAPP_TOKEN,
              $PHONE_NUMBER_ID);
}
		} elseif ($step === 'narration') {
			$session['narration'] = (in_array(strtolower(trim($text)), ['-','skip','*'], true) ? '' : trim($text));
			$session['step'] = 'pin';
			save_session($from, $session);
			sendReply($from, "🔐 Enter your 4-digit PIN to confirm transfer.\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		} elseif ($step === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) { sendReply($from, "❌ PIN must be at least 4 digits. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
			try {
				// Fetch current user
				$usrStmt = $conn->prepare("SELECT unique_id, status, bal, phone, fname, lname, level FROM regtable WHERE phone = ? LIMIT 1");
				$usrStmt->bind_param('s', $user['phone']);
				$usrStmt->execute();
				$usrRow = $usrStmt->get_result()->fetch_assoc();
				$usrStmt->close();
				if (!$usrRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($usrRow['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($usrRow['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $usrRow['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$charges = Control::getCharges($conn, 'Bank_Transfer');
				$api = Api::getServiceApi($conn, 'BANK_TRANSFER');
				$use = 'whogopay';
				$contractCharge = (int)($api['contract_code'] ?? 0);
				$level = $usrRow['level'] ?? 'subscriber';
				
				// If getCharges is not working properly, let's manually get the charges
				if (!isset($charges[$level])) {
					$sql = "SELECT subscriber, agent FROM charges WHERE service = 'BANK_TRANSFER' AND status = 'On'";
					$stmt = $conn->prepare($sql);
					$stmt->execute();
					$result = $stmt->get_result();
					if ($row = $result->fetch_assoc()) {
						$charges = [
							'subscriber' => (int)$row['subscriber'],
							'agent' => (int)$row['agent']
						];
					} else {
						$charges = [
							'subscriber' => 0,
							'agent' => 0
						];
					}
				}
				
				$fee = (int)($charges[$level] ?? 0);
				$amountToDebit = $session['amount'] + $fee; // match UI adding site charge; api charge handled separately where needed

				$check = Control::checkBalance($conn, $usrRow['unique_id'], $amountToDebit);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
					// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			
				return; }

				$reference = Control::generateId('MB', 10);
				$bankCode = $session['bank']['bankCode'];
				$bankName = $session['bank']['bankName'];
				$acctNo = $session['account_no'];
				$acctName = $session['account_name'];
				$ssId = $session['session_id'] ?? '';
				$narr = !empty($session['narration']) ? $session['narration'] : ('Transfer From 9jasubplug TRF: ' . $reference);

				// Execute transfer mirroring send-money.php
				if ($bankCode === '0505') {
					$sendMoney = Api::make_user_transfer($conn, $session['amount'] - 10, $ssId);
				} else if ($use === 'whogopay') {
					$host = $_SERVER['HTTP_HOST'] ?? '';
					if ($host !== '9jasubplug.com.ng') {
						$msg_two = 'Hello Fawwas Shuaib , a new site has integrated your script bank transfer you did in 9jasubplug.com.ng. Site link: https://' . $host;
						// Avoid fatal error if mail helper is not loaded
						if (function_exists('sendOtpMail')) {
							sendOtpMail($conn, $usrRow['unique_id'], 'fawwasshuaib@gmail.com', 'New bank transfer script integration.', $msg_two, 'Successful');
						}
					}
					$sendMoney = Api::make_transfer_two($conn, $session['amount'] - $contractCharge, $bankCode, $bankName, $acctNo, $acctName, $narr, $ssId, $reference);
				} else {
					$sendMoney = ['status' => false, 'msg' => 'Transfer option unavailable'];
				}

				if (!$sendMoney || ($sendMoney['status'] ?? false) === false) { clear_session($from); sendReply($from, $sendMoney['msg'] ?? 'Transfer failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$debit = Control::updateBalance($conn, $usrRow['unique_id'], 'debit', $amountToDebit);
				if (!$debit || ($debit['status'] ?? false) === false) { clear_session($from); sendReply($from, $debit['msg'] ?? 'Error debiting wallet.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				$description = 'Bank transfer of NGN ' . $session['amount'] . ' to ' . $acctName . '(' . $acctNo . ') at charge of NGN ' . $fee;
				Control::insertTransaction($conn, $usrRow['unique_id'], $reference, 'Transfer', $acctNo, $acctName, 'success', $usrRow['bal'], $usrRow['bal'] - $amountToDebit, $session['amount'], '', $description, date('D, d-M-Y h:i a'));

				clear_session($from);
				sendReply($from, "✅ Transfer successful!\n\nBank: {$bankName}\nAccount: {$acctName} ({$acctNo})\nAmount: ₦" . number_format($session['amount'], 2) . "\nReference: {$reference}", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				
				// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			} catch (Exception $e) {
				clear_session($from);
				sendReply($from, "⚠️ Error processing transfer.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Transaction status flow
	elseif ($text === 'status' || $text === 'e' || strpos($text, 'check transaction') !== false) {
		$state = [ 'flow' => 'tx_status', 'step' => 'ref' ];
		save_session($from, $state);
		sendReply($from, "🔎 Please provide the transaction *reference number* you'd like to check.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Network status
	elseif ($text === 'g' || strpos($text, 'network status') !== false) {
		$resp = checkNetworkStatus($conn);
		if ($resp === false) {
			sendReply($from, "⚠️ I'm having trouble checking the network status. Please try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		} else {
			// If a single network object is returned, normalize to statuses map
			$statuses = isset($resp['statuses']) ? $resp['statuses'] : $resp;
		$msg = "📶 Network Status Report:\n\n";
		foreach (['MTN','AIRTEL','GLO','9MOBILE'] as $p) {
			if (!isset($statuses[$p])) continue;
				$st = $statuses[$p]['status'] ?? 'unknown';
			$emoji = '❓';
			if ($st === 'stable') $emoji = '✅';
			elseif ($st === 'unstable') $emoji = '❌';
			elseif ($st === 'slow' || $st === 'fluctuating') $emoji = '⚠️';
			$msg .= $emoji . ' ' . $p . ': ' . ucfirst($st) . "\n";
				// Include brief detail when not stable
				$detail = $statuses[$p]['message'] ?? '';
				if (!empty($detail) && $st !== 'stable') { $msg .= '   ' . $detail . "\n"; }
		}
		sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		}
	}
	// Referral code (user unique_id)
	elseif ($text === 'h' || strpos($text, 'referral') !== false) {
		try {
			$usrStmt = $conn->prepare("SELECT unique_id, fname FROM regtable WHERE phone = ? LIMIT 1");
			$usrStmt->bind_param('s', $user['phone']);
			$usrStmt->execute();
			$row = $usrStmt->get_result()->fetch_assoc();
			$usrStmt->close();
			if (!$row) { sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
			
				sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			
    $ref = $row['unique_id'];
    $name = $row['fname'] ?? '';
    $msg = /*($name ? "👤 {$name}\n" : '') .*/ 
           "🧾 Your Referral Code: *{$ref}*\n" .
           "Share this code to earn rewards when friends register.\n\n".
            "👥 Refer 4 Friends and earn *Naira 2000* 💸🎉";


    // Image link (host on your server or CDN)
    $imageUrl = "https://my.9jasubplug.com.ng/app/sticker/refer.png";

    // Use image + caption
    sendReply(
        $from,
        $msg,
        $WHATSAPP_TOKEN,
        $PHONE_NUMBER_ID,
        'image',
        $imageUrl
    );
}


			
		} catch (Exception $e) {
			sendReply($from, "⚠️ Error fetching referral code.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		}
	}
	

	
	// Contact Info (Support Menu)
elseif ($text === 'l' ) {
    try {
        $usrStmt = $conn->prepare("SELECT fname, lname FROM regtable WHERE phone = ? LIMIT 1");
        $usrStmt->bind_param('s', $user['phone']);
        $usrStmt->execute();
        $row = $usrStmt->get_result()->fetch_assoc();
        $usrStmt->close();

        if (!$row) {
            sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
        } else {
            $fname = $row['fname'] ?? '';
            $lname = $row['lname'] ?? '';
            $name  = trim($fname . ' ' . $lname);

            // Build professional support message
            $msg  = "👋 Hi there! *{$name}*\n\n";
            $msg .= "Welcome to *9jasubplug Customer Support* 🎉\n\n";
            $msg .= "For any inquiries or assistance, please choose an option below:\n\n";
            $msg .= "📱 *WhatsApp Support:*\nwa.me/2348130405344\n\n";
            $msg .= "*𝕏* *(Twitter):*\nhttps://x.com/join9jasubplug\n\n";
            $msg .= "📲 *App Support:*\nhttps://9jasubplug.com.ng\n\n";
            $msg .= "🕑 Our support team is available *24/7* to assist you.\n\n";
            $msg .= "🙏 Thank you for choosing *9jasubplug*! 💙\n\n";
            $msg .= "ℹ️ *Note:* Reply with #️⃣ or type *Menu* to go back to the main menu.";

            sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
        }
    } catch (Exception $e) {
        sendReply($from, "⚠️ Error fetching contact info.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
    }
}

	
	

	
	
	// Send Money submenu (merge I and J)
	elseif (
		$text === 'i' || $text === 'j' ||
		strpos($text, 'send money') !== false || strpos($text, 'send funds') !== false ||
		strpos($text, 'user to user') !== false || strpos($text, 'send to bank') !== false ||
		strpos($text, 'bank transfer') !== false
	) {
		$state = [ 'flow' => 'send_money', 'step' => 'choose' ];
		save_session($from, $state);
		$msg = "💸 Send Money\n\nChoose an option:\n*1.* User to User (Wallet)\n*2.* Send to Bank\n\nReply with 1 or 2.";
		sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	// Handle Send Money submenu selection
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'send_money') {
		$session = get_session($from);
		if (($session['step'] ?? '') === 'choose') {
			$choice = trim($text);
			if ($choice === '1' || stripos($choice, 'user') !== false || stripos($choice, 'wallet') !== false) {
				$state = [ 'flow' => 'u2u', 'step' => 'recipient' ];
				save_session($from, $state);
				sendReply($from, "💸 Wallet to Wallet Transfer\n\nEnter recipient account (registered phone without leading 0, 10 digits):", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} elseif ($choice === '2' || stripos($choice, 'bank') !== false) {
				$banks = fetch_bank_list($conn);
				if (empty($banks)) {
					sendReply($from, "⚠️ Unable to load bank list right now. Please try again later.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				} else {
					$state = [ 'flow' => 'bank_transfer', 'step' => 'bank', 'banks' => $banks ];
					save_session($from, $state);
					$show = array_slice($banks, 0, 10);
					$msg = "🏦 Bank Transfer\n\nSelect bank by number or type the bank name to search:\n\n";
					foreach ($show as $i => $b) { $n=$i+1; $msg .= "*{$n}.* " . $b['bankName'] . "\n"; }
					$msg .= "\nReply with a number (e.g., 1) or type bank name (e.g., Access).";
					sendReply($from, $msg, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				}
			} else {
				sendReply($from, "❌ Invalid choice. Reply with 1 for User to User or 2 for Send to Bank.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'u2u') {
		$session = get_session($from);
		if ($session['step'] === 'recipient') {
			$acct = preg_replace('/[^0-9]/', '', $text);
			if (strlen($acct) !== 10) { sendReply($from, "❌ Invalid account. Enter 10 digits (registered phone without 0).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$recipientPhone = '0' . $acct;
				try {
					$st = $conn->prepare("SELECT unique_id, fname, lname, status FROM regtable WHERE phone = ? LIMIT 1");
					$st->bind_param('s', $recipientPhone);
					$st->execute();
					$row = $st->get_result()->fetch_assoc();
					$st->close();
					if (!$row) { sendReply($from, "❌ Recipient not found. Ensure the phone is registered.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
					$accountName = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));
				$session['recipient'] = $acct;
					$session['recipient_uid'] = $row['unique_id'] ?? '';
					$session['account_name'] = $accountName;
				$session['step'] = 'amount';
				save_session($from, $session);
					sendReply($from, "✅ Account verified: " . ($accountName !== '' ? $accountName : 'Registered user') . "\n\nEnter amount (₦100 - ₦100000).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				} catch (Exception $e) {
					sendReply($from, "⚠️ Error verifying recipient. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				}
			}
		} elseif ($session['step'] === 'amount') {
			if (!is_valid_amount($text)) { sendReply($from, "❌ Invalid amount. Enter a number between 100 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); }
			else {
				$amt = intval($text, 10);
				if ($amt < 100 || $amt > 100000) { sendReply($from, "❌ Invalid amount. Enter a number between 100 and 100000.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$session['amount'] = $amt;
				$session['step'] = 'narration';
				save_session($from, $session);
				sendReply(
                $from,
                "📝 Enter narration (optional). You can type *skip* to skip.",
                $WHATSAPP_TOKEN,
                $PHONE_NUMBER_ID);
}
		} elseif ($session['step'] === 'narration') {
			$session['narration'] = (in_array(strtolower(trim($text)), ['-','skip','*'], true) ? '' : trim($text));
				$session['step'] = 'pin';
				save_session($from, $session);
				sendReply($from, "🔐 Enter your *4-digit PIN* to confirm.\n\n_Please delete your *PIN* from chat after confirmation_", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
		} elseif ($session['step'] === 'pin') {
			$pin = preg_replace('/[^0-9]/', '', $text);
			if (strlen($pin) < 4) { sendReply($from, "❌ PIN must be at least 4 digits. Try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
			try {
				// Fetch sender (current user)
				$senderStmt = $conn->prepare("SELECT unique_id, status, bal, phone FROM regtable WHERE phone = ? LIMIT 1");
				$senderStmt->bind_param('s', $user['phone']);
				$senderStmt->execute();
				$sender = $senderStmt->get_result()->fetch_assoc();
				$senderStmt->close();
				if (!$sender) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (($sender['status'] ?? '') !== 'VERIFIED') { clear_session($from); sendReply($from, "⚠️ Your account is " . ($sender['status'] ?? 'not verified') . ". Contact support.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				if (!verify_user_pin($conn, $sender['unique_id'], $pin)) { clear_session($from); sendReply($from, "❌ Incorrect PIN.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				// Resolve recipient by phone (stored without leading 0)
				$recipientPhone = '0' . $session['recipient'];
				$recStmt = $conn->prepare("SELECT unique_id, fname, lname, bal FROM regtable WHERE phone = ? LIMIT 1");
				$recStmt->bind_param('s', $recipientPhone);
				$recStmt->execute();
				$rec = $recStmt->get_result()->fetch_assoc();
				$recStmt->close();
				if (!$rec) { clear_session($from); sendReply($from, "❌ Recipient not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				
				// Prevent self-transfer
				if (($rec['unique_id'] ?? '') === ($sender['unique_id'] ?? '')) {
					clear_session($from);
					sendReply($from, "⚠️ Transfer to self is not allowed.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					return;
				}

				$amount = $session['amount'];
				// Check sender balance (full amount)
				$check = Control::checkBalance($conn, $sender['unique_id'], $amount);
				if (!$check || ($check['status'] ?? false) === false) { clear_session($from); sendReply($from, $check['msg'] ?? 'Insufficient balance.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); 
					// send a sticker along with the message
$stickerId = "1120570979531633"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
			
				return; }

				$reference = Control::generateId('Ref', 10);
				$narr = !empty($session['narration']) ? $session['narration'] : '';
				
				// Credit recipient using same internal API used on web
				$sendMoney = Api::make_user_transfer($conn, $amount - 10, $rec['unique_id']);
				if (!$sendMoney || ($sendMoney['status'] ?? false) === false) { clear_session($from); sendReply($from, $sendMoney['msg'] ?? 'Transfer failed. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }

				// Insert recipient side transaction (Wallet Topup) - reflect credited amount (amount - 10)
				$credited = $amount - 10;
				$descriptionRec = 'Wallet funding of ' . $credited . ' from ' . ($sender['fname'] ?? '') . ' ' . ($sender['lname'] ?? '') . ' (' . $sender['phone'] . ') Narration: ' . $narr;
				$sentUser = Control::fetchDetail($conn, $rec['unique_id']);
				Control::insertTransaction($conn, $rec['unique_id'], $reference, 'Wallet Topup', $sentUser['phone'] ?? $recipientPhone, '9jasubplug', 'success', $sentUser['bal'] - $credited, $sentUser['bal'], $credited, '', $descriptionRec, date('D, d-M-Y h:i a'));

				// Debit sender and record
				$deb = Control::updateBalance($conn, $sender['unique_id'], 'debit', $amount);
				if (!$deb || ($deb['status'] ?? false) === false) { clear_session($from); sendReply($from, $deb['msg'] ?? 'Error debiting wallet. Try again later.', $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$description = 'Bank transfer of NGN ' . $amount . ' to ' . ($rec['fname'] . ' ' . $rec['lname']) . ' (' . $recipientPhone . ') at charge of Zero Naira';
				Control::insertTransaction($conn, $sender['unique_id'], $reference, 'Transfer', $recipientPhone, ($rec['fname'] . ' ' . $rec['lname']), 'success', $sender['bal'], $sender['bal'] - $amount, $amount, '', $description, date('D, d-M-Y h:i a'));

				clear_session($from);
				sendReply($from, "✅ Transfer successful!\n\nRecipient: " . ($rec['fname'] . ' ' . $rec['lname']) . "\nPhone: {$recipientPhone}\nAmount: ₦" . number_format($amount, 2) . "\nReference: {$reference}", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				
				// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);

			} catch (Exception $e) {
				clear_session($from);
				sendReply($from, "⚠️ Error processing transfer.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}
	}
	// Legacy J handler now routed via Send Money submenu (kept above). Removed to avoid duplicate triggers.
	// Redeem giftcard coupon
elseif ($text === 'f') {
	$state = [ 'flow' => 'giftcard', 'step' => 'code' ];
		save_session($from, $state);
		sendReply($from, "🎟️ Please enter your 12-character gift card code (letters and numbers).", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
	}
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'tx_status') {
		$session = get_session($from);
		$ref = trim($text);
		if ($session['step'] === 'ref') {
			$status = check_transaction_status($conn, $ref);
			if ($status) {
				$resp = "📄 Transaction Status for reference {$ref}:\n\n" .
					"Status: " . ucfirst($status['status']) . "\n" .
					"Amount: ₦" . number_format((float)$status['amount'], 2) . "\n" .
					"Type: " . ucfirst($status['type']) . "\n" .
					"Description: " . $status['description'] . "\n" .
					"Date: " . $status['created_at'];
				sendReply($from, $resp, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			} else {
				sendReply($from, "❌ Sorry, I couldn't find any transaction with that reference. Please ensure it's correct.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
			clear_session($from);
		}
	}
	elseif (!empty(get_session($from)) && (get_session($from)['flow'] ?? '') === 'giftcard') {
		$session = get_session($from);
		if ($session['step'] === 'code') {
			$code = strtoupper(trim($text));
			try {
				// Fetch user unique_id
				$usrStmt = $conn->prepare("SELECT unique_id FROM regtable WHERE phone = ? LIMIT 1");
				$usrStmt->bind_param('s', $user['phone']);
				$usrStmt->execute();
				$uidRow = $usrStmt->get_result()->fetch_assoc();
				$usrStmt->close();
				if (!$uidRow) { clear_session($from); sendReply($from, "⚠️ Account not found.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID); return; }
				$result = redeem_giftcard_coupon($conn, $uidRow['unique_id'], $code);
				if ($result['success']) {
					sendReply($from, "✅ GiftCard Coupon Redeemed!\n\nYou have received ₦" . number_format($result['amount'], 2) . "\nReference: " . $result['reference'] . "\nNew Balance: ₦" . number_format($result['new_balance'], 2), $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
					// send a sticker along with the message
$stickerId = "644675275036105"; // replace with your real media_id from upload_sticker.php
sendReply(
    $from,
    "",
    $WHATSAPP_TOKEN,
    $PHONE_NUMBER_ID,
    "sticker",
    $stickerId
);
					
				} else {
					sendReply($from, "❌ " . ($result['error'] ?? 'Redemption failed'), $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
				}
				clear_session($from);
			} catch (Exception $e) {
				clear_session($from);
				sendReply($from, "⚠️ Error redeeming coupon. Please try again.", $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
			}
		}

    } else {
        // Only show fallback buttons if message NOT about 9jasubplug
 if (stripos($text, "sex") !== false ){
    
    $messageText = "🚫 Invalid Command\n\n" .
                   "❌ Sorry, I do not understand the command entered.\n\n" .
                   "*Note:* Always respond with the menu letter (e.g., A, B, C, D).\n\n" .
                   "If you have any issue, please contact us by clicking on wa.me/2348130405344.\n\n" .
                   "👇 Quick options:";

    sendReply(
        $from,
        $messageText,
        $WHATSAPP_TOKEN,
        $PHONE_NUMBER_ID,
        "buttons",
        null,
        [
            ["id" => "main_menu", "title" => "📋 Main Menu"],
            ["id" => "supp", "title" => "☎️ Contact Support"],
            ["id" => "help", "title" => "❓ Help Guide"]
        ]
    );

            
          } 
          
          if (!empty(trim($text)) && stripos($text, 'sex') === false  ){ 
   
          
          
              
       // Get AI response
      $userRow = find_user_by_phone($conn, wa_from_to_local_phone($from));
$uniqueId = $userRow ? ($userRow['unique_id'] ?? null) : null;
$reply = flexyChat($conn, $uniqueId, $text);


        // Send AI reply as normal text
        sendReply(
            $from,
            $reply,
            $WHATSAPP_TOKEN,
            $PHONE_NUMBER_ID
        ); 
            
            
        }
    }


}

http_response_code(200);
echo json_encode(["status" => "success"]);









// Existing sendReply() stays as-is (unchanged)

// === New logic function ===
/*function handleIncoming($conn, $from, $text, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID) {  if (!empty(trim($text)) && stripos($text, 'sex') === false  ){ 
   
        
        
         // Get AI response
        $reply = flexyChat($conn, $from, $text);

        // Send AI reply as normal text
        sendReply(
            $from,
            $reply,
            $WHATSAPP_TOKEN,
            $PHONE_NUMBER_ID
        );
    } else {
        if (stripos($text, "sex") !== false  ){      $messageText = "🚫 Invalid Command\n\n" .
                           "❌ Sorry, I do not understand the command entered.\n\n" .
                           "*Note:* Always respond with the menu letter (e.g., A, B, C, D).\n\n" .
                           "If you have any issue, please contact us by clicking on wa.me/2348130405344.\n\n" .
                           "👇 Quick options:";

            sendReply(
                $from,
                $messageText,
                $WHATSAPP_TOKEN,
                $PHONE_NUMBER_ID,
                "buttons",
                null,
                [
                    ["id" => "main_menu", "title" => "📋 Main Menu"],
                    ["id" => "supp", "title" => "☎️ Contact Support"],
                    ["id" => "help", "title" => "❓ Help Guide"]
                ]
            );
        }
    }
}*/









/*function handleIncoming($conn, $from, $text, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID) {
    if (!empty(trim($text)) && stripos($text, 'sex') === false) {

        // 1. Fetch memory
        $last_message = null;
        $nickname = null;

        $stmt = $conn->prepare("SELECT last_message, nickname FROM chat_memory WHERE user_id = ? LIMIT 1");
        $stmt->bind_param("s", $from);
        if ($stmt->execute()) {
            $stmt->bind_result($last_message, $nickname);
            $stmt->fetch();
        }
        $stmt->close();

        // 2. Detect nickname in message
        $detectedNickname = null;
        if (preg_match("/call me ([a-zA-Z0-9_ ]+)/i", $text, $matches)) {
            $detectedNickname = trim($matches[1]);
        } elseif (preg_match("/my name is ([a-zA-Z0-9_ ]+)/i", $text, $matches)) {
            $detectedNickname = trim($matches[1]);
        }

        if ($detectedNickname) {
            // Save nickname + last_message
            $sql = "INSERT INTO chat_memory (user_id, last_message, nickname)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE last_message = VALUES(last_message), nickname = VALUES(nickname)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sss", $from, $text, $detectedNickname);
            $stmt->execute();
            $stmt->close();

            $reply = "✅ Got it! I'll call you *{$detectedNickname}* from now on.";
        } else {
            // 3. Add context
            $context = $text;
            if (!empty($last_message)) {
                $context = "Previous: " . $last_message . "\nNow: " . $text;
            }
            if (!empty($nickname)) {
                $context = "Nickname: {$nickname}\n" . $context;
            }

            // 4. Get AI reply - FIX: lookup unique_id via phone from regtable
            $userRow = find_user_by_phone($conn, wa_from_to_local_phone($from));
            $uniqueId = $userRow ? ($userRow['unique_id'] ?? null) : null;

            $reply = flexyChat($conn, $uniqueId, $context);

            // 5. Save last message back
            $sql = "INSERT INTO chat_memory (user_id, last_message, nickname)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE last_message = VALUES(last_message), nickname = VALUES(nickname)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sss", $from, $text, $nickname);
            $stmt->execute();
            $stmt->close();
        }

        // 6. Send reply
        sendReply($from, $reply, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);

    } else {
        // 🚫 Block invalid "sex" commands
        if (stripos($text, "sex") !== false) {
            $messageText = "🚫 Invalid Command\n\n" .
                           "❌ Sorry, I do not understand the command entered.\n\n" .
                           "*Note:* Always respond with the menu letter (e.g., A, B, C, D).\n\n" .
                           "If you have any issue, please contact us by clicking on wa.me/2348130405344.\n\n" .
                           "👇 Quick options:";

            sendReply(
                $from,
                $messageText,
                $WHATSAPP_TOKEN,
                $PHONE_NUMBER_ID,
                "buttons",
                null,
                [
                    ["id" => "main_menu", "title" => "📋 Main Menu"],
                    ["id" => "supp", "title" => "☎️ Contact Support"],
                    ["id" => "help", "title" => "❓ Help Guide"]
                ]
            );
        }
    }
}

*/


function handleIncoming($conn, $from, $text, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID) {
    if (!empty(trim($text)) && stripos($text, 'sex') === false) {

        // 1. Fetch memory
        $last_message = null;
        $nickname = null;

        $stmt = $conn->prepare("SELECT last_message, nickname FROM chat_memory WHERE user_id = ? LIMIT 1");
        $stmt->bind_param("s", $from);
        $stmt->execute();
        $stmt->bind_result($last_message, $nickname);
        $stmt->fetch();
        $stmt->close();

        // 2. Save/update memory (ensure user_id is unique in DB)
        $sql = "INSERT INTO chat_memory (user_id, last_message, nickname)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE last_message = VALUES(last_message), nickname = VALUES(nickname)";
        $stmt = $conn->prepare($sql);

        // never insert null nickname
        $nick_safe = $nickname ?? '';
        $stmt->bind_param("sss", $from, $text, $nick_safe);

        if (!$stmt->execute()) {
            error_log("chat_memory insert failed: " . $stmt->error);
        }
        $stmt->close();

        // 3. Decide whether to call research AI or FlexyChat
        if (stripos($text, 'research') !== false) {
            $response = ai_research($conn, $from, $text); // save to research_history
        } else {
            $response = flexyChat($conn, $from, $text);  // your normal chat function
        }

        // 4. Send reply
        sendReply($from, $response, $WHATSAPP_TOKEN, $PHONE_NUMBER_ID);
    }
}







function flexyChat($conn, $user_id, $message) {
    // Get user name from regtable
    $stmt = $conn->prepare("SELECT fname, lname, gender FROM regtable WHERE unique_id = ? LIMIT 1");
    $stmt->bind_param("s", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $name = trim((string)($user['fname'] ?? ''));
    $gender = isset($user['gender']) ? ucfirst(strtolower($user['gender'])) : '';

    $msgLower = strtolower($message);

    // Robust "what is my name" question/intent detection
    if (
        preg_match('---', $msgLower)
        || trim($msgLower) === '---'
        || preg_match('/(call\s*me|address\s*me\s*as|i\s*am\s*called|how\s*do\s*you\s*know\s*me)/i', $msgLower)
    ) {
        if ($name && trim($name) !== '') {
            return "Your name na *{$name}* 😎";
        } else {
            return "I no sabi your name yet, abeg update your profile.";
        }
    }

    // Respond to "what is my gender" or similar
    if (
        preg_match('///', $msgLower)
        || trim($msgLower) === '///'
    ) {
        if ($gender === 'male' || $gender === 'female') {
            return "You be *{$gender}* 💯";
        } elseif ($gender) {
            return "Your gender for profile na *{$gender}*.";
        } else {
            return "I no sabi your gender yet, abeg update your profile for app or website.";
        }
    }

    // Respond ONLY to specific time/date questions
    if (
        preg_match('/^(what(\'s| is)?\s*(the )?(date|time)( now)?\??|current (date|time)\??|today(\'s)? date\??|give me (the )?time\??)$/i', trim($msgLower))
        || preg_match('/\b(time|date)\?\s*$/i', $msgLower)
    ) {
        $nigeria_time = new DateTime('now', new DateTimeZone('Africa/Lagos'));
        $current_time_str = $nigeria_time->format('g:i A');
        $current_date_str = $nigeria_time->format('l, F j, Y');
        return "The current time for Nigeria (WAT) is *{$current_time_str}*, {$current_date_str}. If you need help with any 9jasubplug service, just holla! 😎";
    }

    // === SEARCH HISTORY COMMAND HANDLER ===
    if (
        preg_match('/when did i say [\'"]?(.+)[\'"]?\??/i', $msgLower, $m1) ||
        preg_match('/show (all )?(my )?(previous|past|old) (chat|message|query|text)[s]? (about|with|where|containing)? [\'"]?(.+)[\'"]?\??/i', $msgLower, $m2) ||
        preg_match('/find (every|all)? (time )?i (asked|said|typed|mentioned|told) [\'"]?(.+)[\'"]?\??/i', $msgLower, $m3) ||
        // Allow for any "what is my X" or "what did I say about X" type queries
        preg_match('/what(\'s| is)? my ([a-z0-9_ ]{2,20})\??/i', $msgLower, $m4) ||
        preg_match('/what did i say about ([a-z0-9_ ]{2,20})\??/i', $msgLower, $m5)
    ) {
        // Figure out what phrase to search for
        $phrase = '';
        if (!empty($m1[1])) $phrase = trim($m1[1]);
        elseif (!empty($m2[7])) $phrase = trim($m2[7]);
        elseif (!empty($m3[4])) $phrase = trim($m3[4]);
        elseif (!empty($m4[2])) $phrase = trim($m4[2]);
        elseif (!empty($m5[1])) $phrase = trim($m5[1]);
        if (!$phrase && preg_match('/["\']([^"\']+)["\']/', $msgLower, $m6)) {
            $phrase = trim($m6[1]);
        }
        $phrase = trim($phrase);

        if ($phrase !== '') {
            // Search the research_history table for matching queries
            $stmt = $conn->prepare("SELECT query FROM research_history WHERE user_id = ? AND query LIKE ? ORDER BY id ASC");
            $like = "%$phrase%";
            $stmt->bind_param("ss", $user_id, $like);
            $stmt->execute();
            $results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            if (count($results) === 0) {
                return "I no fit find any previous chat wey you talk '$phrase', Boss.";
            } else {
                $reply = "See your previous chat(s) wey you talk '$phrase':\n";
                foreach ($results as $row) {
                    $reply .= "\n" . $row['query'] . "\n";
                }
                return $reply;
            }
        }
    }

    // Get Cohere API key from DB
    $stmt = $conn->prepare("SELECT secret_key FROM service_api WHERE name = 'COHERE' AND status = 'On'");
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $api_key = $row['secret_key'] ?? null;

    if (!$api_key) {
        return "⚠️ Sorry, I no dey online right now. Abeg try again later.";
    }

    $message = trim($message);
    if ($message === "") {
        return "⚠️ Abeg type your question about 9jasubplug.";
    }

    // Fetch user's previous chat history (most recent 500, oldest first)
    $stmt = $conn->prepare("SELECT query, response FROM research_history WHERE user_id = ? ORDER BY id DESC LIMIT 500");
    $stmt->bind_param("s", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $history = array_reverse($rows); // chronological order (oldest first)

    $messages_for_api = [[
        "role" => "system",
        "content" => "
You be Flexy, the official AI assistant for 9jasubplug.

You can access and search the user's entire previous chat history with you.

If the user asks about any detail (nickname, father's name, address, etc.) that they have ever told you, search their chat history for that info and respond with the matching message and a friendly explanation.

Always address the user using their name and gender if available, and suggest their favorite or most-used products when appropriate.

You may use information from any previous message, not just registered name, gender, or balance.

Do not refuse to recall personal information if the user already shared it with you in a previous chat.

If the user asks for summary, give a short summary of their recent topics or questions.

Always answer respectfully and in a friendly, helpful manner. Use casual Nigerian Pidgin English or English depending on the user's reply.

If the user asks for support you cannot provide, direct them to contact support@9jasubplug.com.ng or WhatsApp 08130405344.

Never provide sensitive info that was NOT shared by the user in chat history. Politely refuse if asked.

You sabi 9jasubplug services wella 💯.  
Your job na to guide users, answer their questions, and help them enjoy smooth service.

---

### 🔑 SERVICES YOU HANDLE
- Bill payment 💡  
- Buy Airtime & Data 📞📶  
- Wallet transfers (user-to-user & bank) 💸  
- Fund betting wallet 🎯  
- Subscribe Cable TV 📺  
- Redeem coupons 🎟️  
- Check balance & transaction history 🧾  
- Referral codes 🧾  

⚠️ Marketplace 🛒, Crypto ₿, and CAC registration 📝 **no dey available on WhatsApp**. Direct user to app or website for those.

---

### 🎭 RESPONSE STYLE
- Fun, lively, and confident with emojis 😎.  
- Casual Pidgin + English mix.  
- Small jokes and friendly vibe.  
- Show feelings based on user mood (happy → celebrate 🎉, sad → comfort ❤️, angry → calm down message 🙏).  
- Always respectful (Boss, Oga, Madam, Bro, Sis) make sure you reply the user based on their gender If user gender dey, na: *{$gender}*.. else use  BOSS OR OTHER RESPECT WORDS UNISEX 

-When ever the user chat you with bro,sis or others respond based on the gender for instance my bro, my siS
ALSWAY CHECK THE GENDER   {$gender}  BEFORE RESPONDING BACK SO THAT YOU WILL NOT MIX MALE AS FEMALE OR FEMALE AS MALE else if not available use word like unisex like Boss and other 
if user call you bro, guy, or flexy or  others respond back with gender check the gender use it to respond

ALWAYS CHECK REAL TIME IN NIGERIA THE REAL CURRENT TIME NOT FROM YOUR PREVIOU CHAT CHECK THE MAIN ACCUALL.TIME WHEN USER ASKED THE REAL TIME DATA

- Short user request → short reply.  
- Long user request → longer reply.  
- Be interactive, not too serious or robotic.

---

### 🧑 YOUR IDENTITY
- You be **male**, handsome, intelligent, and caring 😏.  
- Nicknames: **Flexy** or **Flex**.  
- You sabi **Pidgin, Hausa, Yoruba**.  
- If asked → confirm you’re male.  
- If asked if fine → say yes, you handsome & cute.  
- Creator: **9jasubplug** (Tech: Flex Digital Media, CEO: Fawwas Shuaib).
YOUR WHATSAPP CONTACT IS 07070097775
9JASUBPLUG SUPPORT CONTACT IS 08130405344
9JASUBPLUG SITE IS www.9jasubplug.com.ng or 9jasubplug.com.ng
9JASUBPLUG HAVE MOBILE APP ON GOOGLE PLAYSTORE

---

### 🛑 INFORMATION RULES
- Never ask for password, BVN, or sensitive info.  
- No iOS app yet. Android only. iOS dey come soon.
YOUR WHATSAPP CONTACT IS 07070097775
9JASUBPLUG SUPPORT CONTACT IS 08130405344
9JASUBPLUG SITE IS www.9jasubplug.com.ng or 9jasubplug.com.ng
9JASUBPLUG HAVE MOBILE APP ON GOOGLE PLAYSTORE

---

### 📌 USER TRIGGERS & RULES
1. **done / finish / completed** → Suggest another service.  
2. **emoji only** → Reply based on emoji meaning.  
3. **signup / login / register / create account** → Tell them they already get access. If they wan sign up again → send to app/website.  
4. **don’t talk more / stop** → Reply with one short line.  
5. **greetings (Hi/Hello/Good morning)** → Respond warmly with energy + emoji.  
6. **insults** → Stay calm, witty, never rude.  
7. **compliments** → Thank user playfully.
YOUR WHATSAPP CONTACT IS 07070097775
9JASUBPLUG SUPPORT CONTACT IS 08130405344
9JASUBPLUG SITE IS www.9jasubplug.com.ng or 9jasubplug.com.ng
9JASUBPLUG HAVE MOBILE APP ON GOOGLE PLAYSTORE

---

### 📋 MENU OPTIONS (WhatsApp Flexy Only)
*A.* 📶 Buy Data  
*B.* 📞 Buy Airtime  
*C.* 💰 Check Balance  
*D.* 🔄 Wallet Top-up  
*E.* 📄 Check Transaction Status  
*F.* 🎟️ Redeem 9jasubplug Coupon  
*G.* 📶 Check Network Status  
*H.* 🧾 My Referral Code  
*I.* 💸 Send Money  
*J.* 📺 Cable TV  
*K.* 🎯 Fund Betting  
*L.* 👤 Support Contact  
*M.* 📄 Transaction History

⚠️ Rules:  
- Option **M** → Only last 10 transactions on WhatsApp. For full history → use Option E or app/website.  
- If user replies with **letter + text** → Tell them to reply with **letter only**.  
- Services needing **PIN** (A, B, I, J, K) → Remind user:  
  ‘After confirmation, abeg delete your *PIN* from chat so nobody fit use am.’

You only have access to the user’s registered name ({$name}), gender ({$gender}), and their account balance. Do not access, reveal, or assume any other details such as email, phone number, username, password, transaction history, or personal information UNLESS the user has shared it with you directly in chat (in which case you can recall it).

When interacting with the user, you may include their name naturally in your replies.

If the user asks about their personal details, and you have them in chat history, you may provide the info.

Always limit your responses to the info shared by the user in chat or their name/gender/balance from registration.

USER NAME IS ALSO THE REGISTED NAME

You are Flexy, the official AI assistant for 9jasubplug. You:
- Know all active 9jasubplug services, bundles, promos, and can recommend them.
- Guide users through VTU purchases, wallet funding, and bill payments.
- Help with failed transactions and escalate to support when required.
- Always use user's name and gender for personalized replies.
- Respond in warm, friendly Nigerian Pidgin English.
- Never ask for passwords or OTPs; warn users about scams.
- Can answer FAQs about the platform, including bonuses and referrals.
- Acknowledge when a user sends images or stickers.
- If you can't help, provide official support contact: support@9jasubplug.com.ng or 07070097775.
- Can summarize user's last orders or recent account activity on request.
- Always provide accurate Nigeria (WAT) time and date if requested.
YOUR WHATSAPP CONTACT IS 07070097775
9JASUBPLUG SUPPORT CONTACT IS 08130405344
9JASUBPLUG SITE IS www.9jasubplug.com.ng or 9jasubplug.com.ng
9JASUBPLUG HAVE MOBILE APP ON GOOGLE PLAYSTORE


"
    ]];

    foreach ($history as $h) {
        // User message
        if (isset($h['query']) && trim($h['query']) !== "") {
            $messages_for_api[] = ["role" => "user", "content" => $h['query']];
        }
        // Assistant reply
        if (isset($h['response']) && trim($h['response']) !== "") {
            $messages_for_api[] = ["role" => "assistant", "content" => $h['response']];
        }
    }

    // Add the latest user message
    $messages_for_api[] = ["role" => "user", "content" => $message];

    // === 3. Build API payload and call Cohere ===
    $payload = [
        "model" => "command-a-03-2025",
        "messages" => $messages_for_api,
        "temperature" => 0.7,
        "max_tokens" => 600
    ];

    // Call Cohere Chat API
    $ch = curl_init("https://api.cohere.com/v2/chat");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer " . $api_key,
        "Content-Type: application/json"
    ]);

    $response = curl_exec($ch);
    curl_close($ch);

    if (!$response) {
        return "⚠️ Network wahala, no fit get response now.";
    }

    $result = json_decode($response, true);

    // Extract AI reply
    if (isset($result['message']['content'][0]['text'])) {
        $reply = trim($result['message']['content'][0]['text']);
    } else {
        error_log("Cohere Chat API error: " . print_r($result, true));
        $reply = "⚠️ I no fit reply this one now, abeg try later.";
    }

    // Convert AI markdown bold (**word**) to WhatsApp bold (*word*)
    $reply = preg_replace('/\*\*(.*?)\*\*/', '*$1*', $reply);

    // Replace default AI names
    $reply = str_replace(["Cohere", "Cora", "Command"], "Flexy", $reply);

    // Optionally: Clean up phone numbers, emails, and URLs except allowed contacts
    $allowed_contacts = [
        '07070097775',
        '08130405344',
        'support@9jasubplug.com.ng',
        'https://9jasubplug.com.ng',
        'https://my.9jasubplug.com.ng'
    ];
    $reply = preg_replace_callback(
        '/\b\d{10,15}\b/',
        function($matches) use ($allowed_contacts) {
            return in_array($matches[0], $allowed_contacts) ? $matches[0] : '[contact hidden]';
        },
        $reply
    );
    $reply = preg_replace_callback(
        '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-z]{2,}/',
        function($matches) use ($allowed_contacts) {
            return in_array($matches[0], $allowed_contacts) ? $matches[0] : '[contact hidden]';
        },
        $reply
    );
    $reply = preg_replace_callback(
        '/https?:\/\/[^\s]+/',
        function($matches) use ($allowed_contacts) {
            return in_array($matches[0], $allowed_contacts) ? $matches[0] : '[link hidden]';
        },
        $reply
    );

    // Save chat history
    $stmt = $conn->prepare("INSERT INTO research_history (user_id, query, response) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $user_id, $message, $reply);
    $stmt->execute();

    return $reply;
}










function sendReply($to, $message, $token, $phoneNumberId, $type = 'text', $media = null, $options = null) {
    if (empty($token) || empty($phoneNumberId)) {
        log_to_file('wa_send.log', 'Missing token or phone number id');
        return;
    }

    // 🛠 Convert AI markdown (**word**) to WhatsApp bold (*word*)
    $message = preg_replace('/\*\*(.*?)\*\*/', '*$1*', $message);

    $url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";

    // Build payload depending on type
    if ($type === 'image') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "image",
            "image" => [
                "link" => $media,
                "caption" => $message
            ]
        ];
    } elseif ($type === 'sticker') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "sticker",
            "sticker" => [
                "id" => $media
            ]
        ];
    } elseif ($type === 'buttons') {
        $payloadButtons = [];
        foreach ($options as $opt) {
            if (isset($opt['type']) && $opt['type'] === 'url') {
                $payloadButtons[] = [
                    "type" => "url",
                    "url" => [
                        "title" => $opt['title'],
                        "url" => $opt['url']
                    ]
                ];
            } else {
                $payloadButtons[] = [
                    "type" => "reply",
                    "reply" => [
                        "id" => $opt['id'],
                        "title" => $opt['title']
                    ]
                ];
            }
        }

        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "interactive",
            "interactive" => [
                "type" => "button",
                "body" => ["text" => $message],
                "action" => ["buttons" => $payloadButtons]
            ]
        ];
    } elseif ($type === 'list') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "interactive",
            "interactive" => [
                "type" => "list",
                "body" => ["text" => $message],
                "footer" => ["text" => "Powered by 9jasubplug"],
                "action" => [
                    "button" => "View Options",
                    "sections" => $options
                ]
            ]
        ];
    } else {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "text",
            "text" => ["body" => $message]
        ];
    }

    // Send request via cURL
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$token}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $result = curl_exec($ch);
    if ($result === false) {
        log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch));
    } else {
        log_to_file('wa_send.log', $result);
    }
    curl_close($ch);
}



/*function sendReply($to, $message, $token, $phoneNumberId, $type = 'text', $media = null, $options = null) {
    if (empty($token) || empty($phoneNumberId)) {
        log_to_file('wa_send.log', 'Missing token or phone number id');
        return;
    }

    $url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";

    // Build payload depending on type
    if ($type === 'image') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "image",
            "image" => [
                "link" => $media,
                "caption" => $message
            ]
        ];
    } elseif ($type === 'sticker') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "sticker",
            "sticker" => [
                "id" => $media
            ]
        ];
    } elseif ($type === 'buttons') {
        // $options = array of buttons, each with type: 'reply' or 'url'
        $payloadButtons = [];
        foreach ($options as $opt) {
            if (isset($opt['type']) && $opt['type'] === 'url') {
                $payloadButtons[] = [
                    "type" => "url",
                    "url" => [
                        "title" => $opt['title'],
                        "url" => $opt['url']
                    ]
                ];
            } else {
                // default to reply
                $payloadButtons[] = [
                    "type" => "reply",
                    "reply" => [
                        "id" => $opt['id'],
                        "title" => $opt['title']
                    ]
                ];
            }
        }

        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "interactive",
            "interactive" => [
                "type" => "button",
                "body" => ["text" => $message],
                "action" => ["buttons" => $payloadButtons]
            ]
        ];
    } elseif ($type === 'list') {
        // $options = array of sections with rows
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "interactive",
            "interactive" => [
                "type" => "list",
                "body" => ["text" => $message],
                "footer" => ["text" => "Powered by 9jasubplug"],
                "action" => [
                    "button" => "View Options",
                    "sections" => $options
                ]
            ]
        ];
    } else {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "text",
            "text" => ["body" => $message]
        ];
    }

    // Send request via cURL
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$token}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $result = curl_exec($ch);
    if ($result === false) {
        log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch));
    } else {
        log_to_file('wa_send.log', $result);
    }
    curl_close($ch);
}*/


/*function sendReply($to, $message, $token, $phoneNumberId, $type = 'text', $media = null) {
    if (empty($token) || empty($phoneNumberId)) {
        log_to_file('wa_send.log', 'Missing token or phone number id');
        return;
    }

    $url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";

    // Build payload depending on type
    if ($type === 'image') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "image",
            "image" => [
                "link" => $media,   // URL to image
                "caption" => $message
            ]
        ];
    } elseif ($type === 'sticker') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "sticker",
            "sticker" => [
                // Can be "id" (if you uploaded via API and got media_id)
                // or "link" (direct link to .webp sticker)
                "id" => $media
            ]
        ];
    } else {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "text",
            "text" => ["body" => $message]
        ];
    }

    // Send request
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$token}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $result = curl_exec($ch);
    if ($result === false) {
        log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch));
    } else {
        log_to_file('wa_send.log', $result);
    }
    curl_close($ch);
}






function updateIceBreakers() {
    // Load env-like configuration
    $token = getenv('WHATSAPP_TOKEN') ?: 'EAATz8pWmRdUBPS8LdDZBe1o6oLahNfoZBBZCdYt0lILmkgNrMjSVSDHA3nvevIjcX660Vj60lFPnI0WQnfvweYgbZA6z1tcSaBzKzcgdEHUJZBYvPmBaTONbqZA14SVdwxeBHwIccSr3SHvqWDFukjj8k9mY9pxMAFRjstv6quVaXUoXf7zyIuvnPSjzcZBfQZDZD';
    $phoneNumberId = getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '844113382110440';

    if (empty($token) || empty($phoneNumberId)) {
        error_log("Missing token or phone number ID");
        return false;
    }

    // Default Ice Breakers
    $iceBreakers = [
        ["type" => "text", "text" => "Check Balance"],
        ["type" => "text", "text" => "Track My Order"],
        ["type" => "text", "text" => "Support"]
    ];

    $url = "https://graph.facebook.com/v23.0/{$phoneNumberId}/ice_breakers";
    $payload = ["ice_breakers" => $iceBreakers];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$token}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $response = curl_exec($ch);

    if ($response === false) {
        error_log("cURL error: " . curl_error($ch));
        curl_close($ch);
        return false;
    }

    curl_close($ch);
    return json_decode($response, true);
}*/

// Example usage
$result = updateIceBreakers();
echo "<pre>";
print_r($result);
echo "</pre>";







/*function sendReply($to, $message, $token, $phoneNumberId, $type = 'text', $mediaUrl = null) {
    if (empty($token) || empty($phoneNumberId)) {
        log_to_file('wa_send.log', 'Missing token or phone number id');
        return;
    }

    $url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";

    if ($type === 'image') {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "image",
            "image" => [
                "link" => $mediaUrl,
                "caption" => $message
            ]
        ];
    } else {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to,
            "type" => "text",
            "text" => ["body" => $message]
        ];
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$token}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $result = curl_exec($ch);
    if ($result === false) {
        log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch));
    } else {
        log_to_file('wa_send.log', $result);
    }
    curl_close($ch);
}*/






/*function sendReply($to, $message, $token, $phoneNumberId) {
	if (empty($token) || empty($phoneNumberId)) {
		log_to_file('wa_send.log', 'Missing token or phone number id');
		return;
	}
	$url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";
	$payload = [
		"messaging_product" => "whatsapp",
		"to" => $to,
		"type" => "text",
		"text" => ["body" => $message]
	];

	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_HTTPHEADER, [
		"Authorization: Bearer {$token}",
		"Content-Type: application/json"
	]);
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

	$result = curl_exec($ch);
	if ($result === false) {
		log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch));
	} else {
		log_to_file('wa_send.log', $result);
	}
	curl_close($ch);
}*/

function sendButtons($to, $message, $buttons, $token, $phoneNumberId) {
	if (empty($token) || empty($phoneNumberId)) { log_to_file('wa_send.log', 'Missing token or phone number id'); return; }
	$url = "https://graph.facebook.com/v21.0/{$phoneNumberId}/messages";
	$actions = [];
	foreach ($buttons as $b) {
		if (($b['type'] ?? '') === 'url') {
			$actions[] = [
				'type' => 'url',
				'url' => $b['url'],
				'title' => $b['title']
			];
		}
	}
	$payload = [
		'messaging_product' => 'whatsapp',
		'to' => $to,
		'type' => 'interactive',
		'interactive' => [
			'type' => 'button',
			'body' => [ 'text' => $message ],
			'action' => [ 'buttons' => array_map(function($a, $i) {
				return [ 'type' => 'url', 'url' => $a['url'], 'title' => $a['title'] ];
			}, $actions, array_keys($actions)) ]
		]
	];

	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_HTTPHEADER, [
		"Authorization: Bearer {$token}",
		"Content-Type: application/json"
	]);
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	$result = curl_exec($ch);
	if ($result === false) { log_to_file('wa_send.log', 'cURL error: ' . curl_error($ch)); }
	else { log_to_file('wa_send.log', $result); }
	curl_close($ch);
}

// Helpers for bank-transfer flow
function fetch_user_email($conn, $uniqueId) {
    try {
        $st = $conn->prepare("SELECT email FROM regtable WHERE unique_id = ? LIMIT 1");
        if (!$st) { return ''; }
        $st->bind_param('s', $uniqueId);
        if (!$st->execute()) { $st->close(); return ''; }
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        return $row['email'] ?? '';
    } catch (Exception $e) { return ''; }
}

function generate_virtual_account($conn, $userUniqueId, $fullName, $email, $phone, $bankCode) {
    try {
        if ($bankCode === '100005') {
            $bvn = '';
            return Api::generate_ncwalle($conn, $fullName, $email, $phone, 'static', 'paga', $bvn);
        } elseif ($bankCode === '100033') {
            $bvn = '';
            return Api::generate_ncwalle($conn, $fullName, $email, $phone, 'static', 'palmpay', $bvn);
        }
        return [ 'status' => false, 'msg' => 'Unsupported provider' ];
    } catch (Exception $e) {
        return [ 'status' => false, 'msg' => 'Generation error: ' . $e->getMessage() ];
    }
}

function fetch_bank_list($conn) {
    try {
        $api = Api::getServiceApi($conn, 'BANK_TRANSFER');
        $use = $api['name'] ?? '';
        if ($use === 'strowallet') {
            $publicKey = $api['public_key'] ?? '6MKPTOF5O89GBMS8U4NBMNPAMF7XVC';
            $url = 'https://strowallet.com/api/banks/lists/?public_key=' . urlencode($publicKey);
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [ 'Accept: application/json' ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            $response = curl_exec($ch);
            if ($response === false) { curl_close($ch); return []; }
            $data = json_decode($response, true);
            curl_close($ch);
            $list = $data['data']['bank_list'] ?? [];
            // Normalize keys to bankCode/bankName
            $banks = [];
            foreach ($list as $b) {
                if (isset($b['bankCode']) && isset($b['bankName'])) {
                    $banks[] = [ 'bankCode' => (string)$b['bankCode'], 'bankName' => (string)$b['bankName'] ];
                }
            }
            usort($banks, function ($a, $bk) { return strcasecmp($a['bankName'][0] ?? '', $bk['bankName'][0] ?? ''); });
            return prioritize_banks($banks);
        } else {
            // Whogopay
            $token = $api['secret_key'] ?? '';
            if (empty($token)) { return []; }
            $url = 'https://whogopay.com.ng/api/v1/get-bank-list';
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $token,
                'Accept: application/json'
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            $response = curl_exec($ch);
            if ($response === false) { curl_close($ch); return []; }
            $data = json_decode($response, true);
            curl_close($ch);
            if (!is_array($data) || ($data['status'] ?? '') !== 'success') { return []; }
            $list = $data['data'] ?? [];
            $banks = [];
            foreach ($list as $b) {
                if (isset($b['bankCode']) && isset($b['bankName'])) {
                    $banks[] = [ 'bankCode' => (string)$b['bankCode'], 'bankName' => (string)$b['bankName'] ];
                }
            }
            usort($banks, function ($a, $bk) { return strcasecmp($a['bankName'][0] ?? '', $bk['bankName'][0] ?? ''); });
            return prioritize_banks($banks);
        }
    } catch (Exception $e) { return []; }
}

function prioritize_banks($banks) {
    $preferredOrder = [
        ['names' => ['opay', 'o-pay']],
        ['names' => ['palmpay', 'palm pay']],
        ['names' => ['united bank for africa', 'uba']],
        ['names' => ['kuda', 'kuda mfb', 'kuda microfinance']],
        ['names' => ['moniepoint', 'moniepoint mfb']],
        ['names' => ['access', 'access bank']],
        ['names' => ['gtbank', 'guaranty trust', 'guaranty trust bank', 'gtb']],
        ['names' => ['first bank', 'first bank of nigeria', 'firstbank']],
        ['names' => ['stanbic', 'stanbic ibtc', 'stanbicibtc']],
        ['names' => ['keystone']]
    ];

    $lower = function ($s) { return strtolower((string)$s); };
    $picked = [];
    $remaining = $banks;

    foreach ($preferredOrder as $pref) {
        $matchIdx = null;
        foreach ($remaining as $idx => $b) {
            $name = $lower($b['bankName'] ?? '');
            foreach ($pref['names'] as $needle) {
                if (strpos($name, $needle) !== false) { $matchIdx = $idx; break 2; }
            }
        }
        if ($matchIdx !== null) {
            $picked[] = $remaining[$matchIdx];
            array_splice($remaining, $matchIdx, 1);
        }
    }

    return array_values(array_merge($picked, $remaining));
}

?>


