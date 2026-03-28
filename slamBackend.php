<?php
session_start();
require_once 'db.php';
require_once 'includes/auth.php';

header('Content-Type: application/json');

function respondJson(bool $success, string $message, array $data = [], int $statusCode = 200): void
{
	http_response_code($statusCode);
	echo json_encode([
		'success' => $success,
		'message' => $message,
		'data' => $data
	]);
	exit();
}

function sanitizeText(string $value): string
{
	return trim($value);
}

function bindParamsDynamic(mysqli_stmt $stmt, string $types, array $params): void
{
	if ($types === '' || empty($params)) {
		return;
	}

	$bindArgs = [$stmt, $types];
	foreach ($params as $index => $value) {
		$bindArgs[] = &$params[$index];
	}

	call_user_func_array('mysqli_stmt_bind_param', $bindArgs);
}

function buildMemoryFilterClause(string $filterRole, string $searchValue): array
{
	$whereClause = ' WHERE 1=1';
	$types = '';
	$params = [];

	if ($filterRole !== '' && $filterRole !== 'All') {
		$whereClause .= ' AND relationType = ?';
		$types .= 's';
		$params[] = $filterRole;
	}

	if ($searchValue !== '') {
		$whereClause .= ' AND (writerName LIKE ? OR relationType LIKE ? OR nickName LIKE ? OR firstImpression LIKE ? OR favoriteMemory LIKE ? OR learnedThing LIKE ? OR futureMessage LIKE ? OR contactInfo LIKE ? OR batchYear LIKE ? OR dateOfBirth LIKE ?)';
		$searchParam = '%' . $searchValue . '%';
		$types .= 'ssssssssss';
		for ($i = 0; $i < 10; $i++) {
			$params[] = $searchParam;
		}
	}

	return [$whereClause, $types, $params];
}

function buildMonthlyTrendMap(array $labels): array
{
	$trendMap = [];
	foreach ($labels as $label) {
		$trendMap[$label] = 0;
	}
	return $trendMap;
}

function ensureDefaultAdmin(mysqli $conn): void
{
	$defaultUserName = 'admin';
	$checkStmt = mysqli_prepare($conn, 'SELECT adminId FROM adminUsers WHERE userName = ? LIMIT 1');
	mysqli_stmt_bind_param($checkStmt, 's', $defaultUserName);
	mysqli_stmt_execute($checkStmt);
	$result = mysqli_stmt_get_result($checkStmt);
	$row = mysqli_fetch_assoc($result);
	mysqli_stmt_close($checkStmt);

	if ($row) {
		return;
	}

	$defaultPasswordHash = password_hash('slam@2026', PASSWORD_DEFAULT);
	$insertStmt = mysqli_prepare($conn, 'INSERT INTO adminUsers (userName, passwordHash, status) VALUES (?, ?, "active")');
	mysqli_stmt_bind_param($insertStmt, 'ss', $defaultUserName, $defaultPasswordHash);
	mysqli_stmt_execute($insertStmt);
	mysqli_stmt_close($insertStmt);
}

function validateImageUpload(array $photoFile): array
{
	if (!isset($photoFile['error']) || $photoFile['error'] !== UPLOAD_ERR_OK) {
		return [false, 'Photo upload is required.'];
	}

	if (($photoFile['size'] ?? 0) > (5 * 1024 * 1024)) {
		return [false, 'Photo size must be 5MB or less.'];
	}

	$tmpName = $photoFile['tmp_name'] ?? '';
	$imageInfo = @getimagesize($tmpName);
	if (!$imageInfo) {
		return [false, 'Only valid image files are allowed.'];
	}

	$allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
	if (!in_array($imageInfo['mime'], $allowedMimeTypes, true)) {
		return [false, 'Only JPG, PNG, and WEBP images are allowed.'];
	}

	return [true, ''];
}

function saveUploadedPhoto(array $photoFile): string
{
	$uploadDir = 'uploads/writerPhotos/';
	if (!is_dir($uploadDir)) {
		mkdir($uploadDir, 0775, true);
	}

	$originalName = $photoFile['name'] ?? '';
	$extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
	if ($extension === '') {
		$extension = 'jpg';
	}

	$safeName = 'writerPhoto_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . $extension;
	$targetPath = $uploadDir . $safeName;

	if (!move_uploaded_file($photoFile['tmp_name'], $targetPath)) {
		respondJson(false, 'Failed to store uploaded photo.', [], 500);
	}

	return $targetPath;
}

ensureDefaultAdmin($conn);

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$validRelationTypes = ['Friend', 'Junior', 'Classmate', 'Colleague', 'Faculty'];

$csrfProtectedActions = ['admin_login', 'admin_logout', 'submit_memory', 'delete_memory', 'clear_memories'];
if ($requestMethod === 'POST' && in_array($action, $csrfProtectedActions, true)) {
	requireCsrfTokenJson();
}

switch ($action) {
	case 'admin_login':
		$userName = sanitizeText($_POST['userName'] ?? '');
		$password = $_POST['password'] ?? '';

		if ($userName === '' || $password === '') {
			respondJson(false, 'Both username and password are required.', [], 422);
		}

		$stmt = mysqli_prepare($conn, 'SELECT adminId, userName, passwordHash, status FROM adminUsers WHERE userName = ? LIMIT 1');
		mysqli_stmt_bind_param($stmt, 's', $userName);
		mysqli_stmt_execute($stmt);
		$result = mysqli_stmt_get_result($stmt);
		$admin = mysqli_fetch_assoc($result);
		mysqli_stmt_close($stmt);

		if (!$admin || !password_verify($password, $admin['passwordHash'])) {
			respondJson(false, 'Invalid username or password.', [], 401);
		}

		if ($admin['status'] !== 'active') {
			respondJson(false, 'Your admin account is inactive.', [], 403);
		}

		$_SESSION['adminId'] = (int)$admin['adminId'];
		$_SESSION['adminUserName'] = $admin['userName'];
		$_SESSION['adminLoginTime'] = time();

		respondJson(true, 'Login successful.', [
			'redirectUrl' => 'adminDashboard.php'
		]);
		break;

	case 'admin_logout':
		session_unset();
		session_destroy();
		respondJson(true, 'Logged out successfully.', [
			'redirectUrl' => 'adminLogin.php'
		]);
		break;

	case 'check_admin_session':
		if (!isAdminLoggedIn()) {
			respondJson(false, 'Not authenticated.', [
				'isLoggedIn' => false
			], 401);
		}

		respondJson(true, 'Session active.', [
			'isLoggedIn' => true,
			'adminUserName' => $_SESSION['adminUserName']
		]);
		break;

	case 'submit_memory':
		$writerName = sanitizeText($_POST['name'] ?? '');
		$relationType = sanitizeText($_POST['relation'] ?? '');
		$dateOfBirth = sanitizeText($_POST['dateOfBirth'] ?? '');
		$nickName = sanitizeText($_POST['nickname'] ?? '');
		$firstImpression = sanitizeText($_POST['impression'] ?? '');
		$favoriteMemory = sanitizeText($_POST['memory'] ?? '');
		$learnedThing = sanitizeText($_POST['learning'] ?? '');
		$futureMessage = sanitizeText($_POST['futureMessage'] ?? '');
		$contactInfo = sanitizeText($_POST['contact'] ?? '');
		$batchYear = sanitizeText($_POST['batch'] ?? '');
		$consent = isset($_POST['consent']) ? $_POST['consent'] : '';

		if (
			$writerName === '' ||
			$relationType === '' ||
			$dateOfBirth === '' ||
			$nickName === '' ||
			$firstImpression === '' ||
			$favoriteMemory === '' ||
			$learnedThing === '' ||
			$futureMessage === '' ||
			$contactInfo === '' ||
			$batchYear === '' ||
			$consent === ''
		) {
			respondJson(false, 'All writer fields are mandatory.', [], 422);
		}

		$dateCheck = DateTime::createFromFormat('Y-m-d', $dateOfBirth);
		if (!$dateCheck || $dateCheck->format('Y-m-d') !== $dateOfBirth) {
			respondJson(false, 'Invalid date of birth format.', [], 422);
		}

		if (!isset($_FILES['photo'])) {
			respondJson(false, 'Photo upload is required.', [], 422);
		}

		[$isValidPhoto, $photoError] = validateImageUpload($_FILES['photo']);
		if (!$isValidPhoto) {
			respondJson(false, $photoError, [], 422);
		}

		$photoPath = saveUploadedPhoto($_FILES['photo']);

		$insertQuery = 'INSERT INTO slamMemories (writerName, relationType, dateOfBirth, photoPath, nickName, firstImpression, favoriteMemory, learnedThing, futureMessage, contactInfo, batchYear) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = mysqli_prepare($conn, $insertQuery);
		mysqli_stmt_bind_param(
			$stmt,
			'sssssssssss',
			$writerName,
			$relationType,
			$dateOfBirth,
			$photoPath,
			$nickName,
			$firstImpression,
			$favoriteMemory,
			$learnedThing,
			$futureMessage,
			$contactInfo,
			$batchYear
		);

		if (!mysqli_stmt_execute($stmt)) {
			mysqli_stmt_close($stmt);
			respondJson(false, 'Failed to save memory. Please try again.', [], 500);
		}

		$memoryId = mysqli_insert_id($conn);
		mysqli_stmt_close($stmt);

		respondJson(true, 'Memory saved successfully.', [
			'memoryId' => $memoryId
		]);
		break;

	case 'fetch_memories':
		requireAdminSessionJson();

		$searchValue = sanitizeText($_GET['searchValue'] ?? $_POST['searchValue'] ?? '');
		$filterRole = sanitizeText($_GET['filterRole'] ?? $_POST['filterRole'] ?? 'All');

		$sql = 'SELECT memoryId, writerName, relationType, dateOfBirth, photoPath, nickName, firstImpression, favoriteMemory, learnedThing, futureMessage, contactInfo, batchYear, createdAt FROM slamMemories WHERE 1=1';
		$types = '';
		$params = [];

		if ($filterRole !== '' && $filterRole !== 'All') {
			$sql .= ' AND relationType = ?';
			$types .= 's';
			$params[] = $filterRole;
		}

		if ($searchValue !== '') {
			$sql .= ' AND (writerName LIKE ? OR relationType LIKE ? OR nickName LIKE ? OR firstImpression LIKE ? OR favoriteMemory LIKE ? OR learnedThing LIKE ? OR futureMessage LIKE ? OR contactInfo LIKE ? OR batchYear LIKE ? OR dateOfBirth LIKE ?)';
			$searchParam = '%' . $searchValue . '%';
			$types .= 'ssssssssss';
			for ($i = 0; $i < 10; $i++) {
				$params[] = $searchParam;
			}
		}

		$sql .= ' ORDER BY createdAt DESC';

		$stmt = mysqli_prepare($conn, $sql);
		if ($types !== '') {
			mysqli_stmt_bind_param($stmt, $types, ...$params);
		}
		mysqli_stmt_execute($stmt);
		$result = mysqli_stmt_get_result($stmt);

		$memories = [];
		while ($row = mysqli_fetch_assoc($result)) {
			$memories[] = [
				'memoryId' => (int)$row['memoryId'],
				'name' => $row['writerName'],
				'relation' => $row['relationType'],
				'dateOfBirth' => $row['dateOfBirth'],
				'photoPath' => $row['photoPath'],
				'nickname' => $row['nickName'],
				'impression' => $row['firstImpression'],
				'memory' => $row['favoriteMemory'],
				'learning' => $row['learnedThing'],
				'futureMessage' => $row['futureMessage'],
				'contact' => $row['contactInfo'],
				'batch' => $row['batchYear'],
				'createdAt' => $row['createdAt']
			];
		}
		mysqli_stmt_close($stmt);

		respondJson(true, 'Memories fetched successfully.', [
			'memories' => $memories
		]);
		break;

	case 'delete_memory':
		requireAdminSessionJson();

		$memoryId = (int)($_POST['memoryId'] ?? 0);
		if ($memoryId <= 0) {
			respondJson(false, 'Invalid memory ID.', [], 422);
		}

		$photoStmt = mysqli_prepare($conn, 'SELECT photoPath FROM slamMemories WHERE memoryId = ? LIMIT 1');
		mysqli_stmt_bind_param($photoStmt, 'i', $memoryId);
		mysqli_stmt_execute($photoStmt);
		$photoResult = mysqli_stmt_get_result($photoStmt);
		$memoryRow = mysqli_fetch_assoc($photoResult);
		mysqli_stmt_close($photoStmt);

		if (!$memoryRow) {
			respondJson(false, 'Memory not found.', [], 404);
		}

		$deleteStmt = mysqli_prepare($conn, 'DELETE FROM slamMemories WHERE memoryId = ?');
		mysqli_stmt_bind_param($deleteStmt, 'i', $memoryId);
		$deleted = mysqli_stmt_execute($deleteStmt);
		mysqli_stmt_close($deleteStmt);

		if (!$deleted) {
			respondJson(false, 'Failed to delete memory.', [], 500);
		}

		$photoPath = $memoryRow['photoPath'];
		if ($photoPath !== '' && file_exists($photoPath)) {
			@unlink($photoPath);
		}

		respondJson(true, 'Memory deleted successfully.');
		break;

	case 'clear_memories':
		requireAdminSessionJson();

		$photoQuery = mysqli_query($conn, 'SELECT photoPath FROM slamMemories');
		$photoPaths = [];
		while ($row = mysqli_fetch_assoc($photoQuery)) {
			if (!empty($row['photoPath'])) {
				$photoPaths[] = $row['photoPath'];
			}
		}

		$deleteAll = mysqli_query($conn, 'DELETE FROM slamMemories');
		if (!$deleteAll) {
			respondJson(false, 'Failed to clear memories.', [], 500);
		}

		foreach ($photoPaths as $photoPath) {
			if (file_exists($photoPath)) {
				@unlink($photoPath);
			}
		}

		respondJson(true, 'All memories cleared successfully.');
		break;

	default:
		respondJson(false, 'Invalid action.', [], 400);
		break;
}
