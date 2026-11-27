<?php
session_start();
include(__DIR__ . "/../db/config.php");

// Security Check
if (!isset($_SESSION["login_user"])) {
    header("location: ../index.php");
    exit();
}

$msg = "";

// ---------- HANDLE DELETE SINGLE LOG ----------
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $stmt = $db->prepare("DELETE FROM email_logs WHERE id = ?");
    $stmt->bind_param("i", $delete_id);
    $stmt->execute();
    $stmt->close();
    
    // Redirect to clear GET params
    $redirect = "manage-email-logs.php";
    if (isset($_GET['campaign_id'])) $redirect .= "?campaign_id=" . intval($_GET['campaign_id']);
    header("Location: " . $redirect);
    exit();
}

// ---------- HANDLE CLEAR ALL LOGS FOR A CAMPAIGN ----------
if (isset($_POST['clear_campaign_logs'])) {
    $cid = intval($_POST['campaign_id']);
    $stmt = $db->prepare("DELETE FROM email_logs WHERE campaign_id = ?");
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    
    $msg = "<div class='alert alert-success alert-dismissible fade show' role='alert'>
        <strong><i class='feather icon-check'></i> Success!</strong> $affected logs deleted for this campaign.
        <button type='button' class='close' data-dismiss='alert'>&times;</button>
    </div>";
}

// ---------- FETCH FILTERS ----------
$filter_campaign = isset($_GET['campaign_id']) ? intval($_GET['campaign_id']) : 0;
$filter_status = isset($_GET['status']) ? $_GET['status'] : 'all';

// Fetch Campaigns for Dropdown
$campaigns_list = mysqli_query($db, "SELECT id, campaign_name FROM email_campaigns ORDER BY id DESC");

// ---------- FETCH LOGS WITH FILTERS ----------
$where_clauses = [];
$params = [];
$types = "";

if ($filter_campaign > 0) {
    $where_clauses[] = "l.campaign_id = ?";
    $params[] = $filter_campaign;
    $types .= "i";
}
if ($filter_status !== 'all') {
    $where_clauses[] = "l.status = ?";
    $params[] = $filter_status;
    $types .= "s";
}

$sql = "SELECT l.*, c.campaign_name 
        FROM email_logs l 
        LEFT JOIN email_campaigns c ON l.campaign_id = c.id";

if (!empty($where_clauses)) {
    $sql .= " WHERE " . implode(" AND ", $where_clauses);
}
$sql .= " ORDER BY l.id DESC LIMIT 1000"; // Limit to prevent memory issues

$stmt = $db->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$logs_result = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Email Logs</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../assets/css/plugins/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .badge-pending { background: #95a5a6; color: #fff; }
        .badge-sent { background: #27ae60; color: #fff; }
        .badge-failed { background: #e74c3c; color: #fff; }
        .badge-bounced { background: #f39c12; color: #fff; }
        .error-text { color: #e74c3c; font-size: 11px; max-width: 200px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; }
    </style>
</head>
<body class="">
    <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>
    <?php include __DIR__ . '/../header.php'; ?>
    <?php include __DIR__ . '/../navbar.php'; ?>

    <section class="pcoded-main-container">
        <div class="pcoded-content">
            <div class="page-header">
                <div class="page-block"><div class="row align-items-center">
                    <div class="col-md-12">
                        <div class="page-header-title"><h5 class="m-b-10">Email Delivery Logs</h5></div>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="../index.php"><i class="feather icon-home"></i></a></li>
                            <li class="breadcrumb-item"><a href="manage-campaign.php">Campaigns</a></li>
                            <li class="breadcrumb-item"><a href="#">Logs</a></li>
                        </ul>
                    </div>
                </div></div>
            </div>

            <div class="row"><div class="col-sm-12"><div class="card">
                <div class="card-header table-card-header">
                    <?php if ($msg) echo $msg; ?>
                    <h6><span data-feather="activity"></span> Delivery Status & Logs</h6>
                    <hr />

                    <!-- FILTER BAR -->
                    <form method="GET" action="" class="mb-4">
                        <div class="row align-items-end">
                            <div class="col-md-4">
                                <label class="form-label">Filter by Campaign</label>
                                <select name="campaign_id" class="form-control">
                                    <option value="0">All Campaigns</option>
                                    <?php while ($c = mysqli_fetch_assoc($campaigns_list)): ?>
                                        <option value="<?php echo $c['id']; ?>" <?php echo $filter_campaign == $c['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($c['campaign_name']); ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Filter by Status</label>
                                <select name="status" class="form-control">
                                    <option value="all" <?php echo $filter_status == 'all' ? 'selected' : ''; ?>>All Status</option>
                                    <option value="sent" <?php echo $filter_status == 'sent' ? 'selected' : ''; ?>>Sent</option>
                                    <option value="failed" <?php echo $filter_status == 'failed' ? 'selected' : ''; ?>>Failed</option>
                                    <option value="pending" <?php echo $filter_status == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="bounced" <?php echo $filter_status == 'bounced' ? 'selected' : ''; ?>>Bounced</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <button type="submit" class="btn btn-primary"><i class="feather icon-filter"></i> Apply Filter</button>
                                <a href="manage-email-logs.php" class="btn btn-secondary"><i class="feather icon-refresh-ccw"></i> Reset</a>
                            </div>
                        </div>
                    </form>

                    <!-- CLEAR LOGS BUTTON (Only visible if a specific campaign is filtered) -->
                    <?php if ($filter_campaign > 0): ?>
                        <form method="POST" action="" class="mb-3 d-inline" onsubmit="return confirm('Are you sure you want to delete ALL logs for this campaign?');">
                            <input type="hidden" name="campaign_id" value="<?php echo $filter_campaign; ?>">
                            <button type="submit" name="clear_campaign_logs" class="btn btn-danger btn-sm">
                                <i class="feather icon-trash"></i> Clear All Logs for this Campaign
                            </button>
                        </form>
                        <hr>
                    <?php endif; ?>

                    <div class="table-responsive">
                        <table id="logsTable" class="table table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Campaign</th>
                                    <th>Recipient Email</th>
                                    <th>Status</th>
                                    <th>Error Message</th>
                                    <th>Sent At</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($logs_result->num_rows > 0): ?>
                                    <?php while ($row = $logs_result->fetch_assoc()): ?>
                                        <tr>
                                            <td><?php echo $row['id']; ?></td>
                                            <td><?php echo htmlspecialchars($row['campaign_name'] ?? 'N/A'); ?></td>
                                            <td><strong><?php echo htmlspecialchars($row['recipient_email']); ?></strong></td>
                                            <td>
                                                <span class="badge badge-<?php echo $row['status']; ?> p-2">
                                                    <?php echo ucfirst($row['status']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if (!empty($row['error_message'])): ?>
                                                    <span class="error-text" title="<?php echo htmlspecialchars($row['error_message']); ?>">
                                                        <?php echo htmlspecialchars($row['error_message']); ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo $row['sent_at'] ? date('d M Y h:i A', strtotime($row['sent_at'])) : '<span class="text-muted">-</span>'; ?></td>
                                            <td class="text-center">
                                                <a href="?delete_id=<?php echo $row['id']; ?><?php echo $filter_campaign ? "&campaign_id=$filter_campaign&status=$filter_status" : ''; ?>" 
                                                   class="btn btn-sm btn-danger" 
                                                   onclick="return confirm('Delete this log record?');" title="Delete Log">
                                                    <i class="feather icon-trash-2"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-4">
                                            No logs found. Logs will appear here after you shoot a campaign.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div></div></div>
        </div>
    </section>

    <script src="../assets/js/vendor-all.min.js"></script>
    <script src="../assets/js/plugins/bootstrap.min.js"></script>
    <script src="../assets/js/pcoded.min.js"></script>
    <script src="../assets/js/plugins/jquery.dataTables.min.js"></script>
    <script src="../assets/js/plugins/dataTables.bootstrap4.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.js"></script>
    <script>
        feather.replace();
        $(document).ready(function() {
            $('.alert').delay(5000).slideUp(300);
            $('#logsTable').DataTable({ 
                "order": [[0, "desc"]], 
                "pageLength": 25,
                "columnDefs": [
                    { "orderable": false, "targets": 6 } // Disable sorting on Action column
                ]
            });
        });
    </script>
</body>
</html>