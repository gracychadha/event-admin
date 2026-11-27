<?php
session_start();
include(__DIR__ . "/../db/config.php");

if (!isset($_SESSION["login_user"])) {
    header("location: ../index.php");
    exit();
}

$msg = "";

// ---------- SAVE (CREATE) CAMPAIGN ----------
if (isset($_POST['save_campaign'])) {
    $campaign_name = mysqli_real_escape_string($db, trim($_POST['campaign_name']));
    $template_id = intval($_POST['template_id']);
    $audience_filter = mysqli_real_escape_string($db, $_POST['audience_filter']);

    // selected_users ab array me aayega checkboxes se
    $selected_ids = $_POST['selected_users'] ?? [];
    $manual_emails = mysqli_real_escape_string($db, trim($_POST['manual_emails']));

    if (empty($campaign_name) || $template_id <= 0) {
        $msg = "<div class='alert alert-danger alert-dismissible fade show' role='alert'>
            <strong><i class='feather icon-x'></i> Error!</strong> Name and Template are required.
            <button type='button' class='close' data-dismiss='alert'>&times;</button></div>";
    } else {
        // Agar koi user select nahi kiya aur manual email bhi nahi hai, toh filter use karna
        if (empty($selected_ids) && empty($manual_emails)) {
            $ids_json = NULL;
            // Count based on filter
            $count = 0;
            $where = "";
            if ($audience_filter === 'paid') $where = "WHERE payment_status = 'paid'";
            if ($audience_filter === 'unpaid') $where = "WHERE payment_status != 'paid'";
            if ($audience_filter === 'all') $where = "";

            $res = mysqli_query($db, "SELECT COUNT(*) as total FROM registered_users $where"); // ⚠️ Prefix check karna
            if ($res) $count = mysqli_fetch_assoc($res)['total'];
        } else {
            $ids_json = !empty($selected_ids) ? json_encode(array_map('intval', $selected_ids)) : NULL;
            $count = count($selected_ids);
            if (!empty($manual_emails)) {
                $count += count(array_filter(array_map('trim', explode(',', $manual_emails))));
            }
        }

        $stmt = $db->prepare("INSERT INTO email_campaigns 
            (campaign_name, template_id, audience_filter, selected_user_ids, manual_emails, total_recipients, status) 
            VALUES (?, ?, ?, ?, ?, ?, 'draft')");
        $stmt->bind_param("sisssi", $campaign_name, $template_id, $audience_filter, $ids_json, $manual_emails, $count);

        if ($stmt->execute()) {
            $msg = "<div class='alert alert-success alert-dismissible fade show' role='alert'>
                <strong><i class='feather icon-check'></i> Success!</strong> Campaign created as DRAFT.
                <button type='button' class='close' data-dismiss='alert'>&times;</button></div>";
        } else {
            $msg = "<div class='alert alert-danger alert-dismissible fade show' role='alert'>
                <strong><i class='feather icon-x'></i> Error!</strong> " . mysqli_error($db) . "
                <button type='button' class='close' data-dismiss='alert'>&times;</button></div>";
        }
        $stmt->close();
    }
}

// ---------- DELETE CAMPAIGN ----------
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);

    // 1. Pehle is campaign ke sare logs delete karo
    $stmt_logs = $db->prepare("DELETE FROM email_logs WHERE campaign_id = ?");
    $stmt_logs->bind_param("i", $delete_id);
    $stmt_logs->execute();
    $stmt_logs->close();

    // 2. Ab campaign delete karo
    $stmt = $db->prepare("DELETE FROM email_campaigns WHERE id = ?");
    $stmt->bind_param("i", $delete_id);
    $stmt->execute();
    $stmt->close();

    header("Location: manage-campaign.php");
    exit();
}

// ---------- FETCH DATA ----------
$templates = mysqli_query($db, "SELECT id, template_name FROM email_templates ORDER BY template_name");

$users_result = mysqli_query($db, "SELECT student_id, first_name, email, payment_status FROM registered_users ORDER BY student_id DESC");

$campaigns = mysqli_query($db, "SELECT c.*, t.template_name 
    FROM email_campaigns c 
    LEFT JOIN email_templates t ON c.template_id = t.id 
    ORDER BY c.id DESC");
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <title>Manage Campaigns</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../assets/css/plugins/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .red-text {
            color: red;
        }

        .badge-draft {
            background: #95a5a6;
            color: #fff;
        }

        .badge-sending {
            background: #f39c12;
            color: #fff;
        }

        .badge-completed {
            background: #27ae60;
            color: #fff;
        }

        .badge-failed {
            background: #e74c3c;
            color: #fff;
        }

        .user-table-container {
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
    </style>
</head>

<body class="">
    <div class="loader-bg">
        <div class="loader-track">
            <div class="loader-fill"></div>
        </div>
    </div>
    <?php include __DIR__ . '/../header.php'; ?>
    <?php include __DIR__ . '/../navbar.php'; ?>

    <section class="pcoded-main-container">
        <div class="pcoded-content">
            <div class="page-header">
                <div class="page-block">
                    <div class="row align-items-center">
                        <div class="col-md-12">
                            <div class="page-header-title">
                                <h5 class="m-b-10">Manage Campaigns</h5>
                            </div>
                            <ul class="breadcrumb">
                                <li class="breadcrumb-item"><a href="../index.php"><i class="feather icon-home"></i></a></li>
                                <li class="breadcrumb-item"><a href="#">Mass Mail Module</a></li>
                                <li class="breadcrumb-item"><a href="#">Campaigns</a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-sm-12">
                    <div class="card">
                        <div class="card-header table-card-header">
                            <?php if ($msg) echo $msg; ?>
                            <div class="d-flex justify-content-between align-items-center">
                                <h6><span data-feather="mail"></span> Email Campaigns</h6>
                                <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#campaignModal" onclick="resetModal()">
                                    <i class="feather icon-plus"></i> New Campaign
                                </button>
                            </div>
                            <hr />
                            <div class="table-responsive">
                                <table id="campaignTable" class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Name</th>
                                            <th>Template</th>
                                            <th>Recipients</th>
                                            <th>Sent</th>
                                            <th>Failed</th>
                                            <th>Status</th>
                                            <th>Created</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (mysqli_num_rows($campaigns) > 0): ?>
                                            <?php while ($row = mysqli_fetch_assoc($campaigns)): ?>
                                                <tr>
                                                    <td><?php echo $row['id']; ?></td>
                                                    <td><strong><?php echo htmlspecialchars($row['campaign_name']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($row['template_name'] ?? 'Deleted'); ?></td>
                                                    <td><?php echo $row['total_recipients']; ?></td>
                                                    <td class="text-success"><?php echo $row['sent_count']; ?></td>
                                                    <td class="text-danger"><?php echo $row['failed_count']; ?></td>
                                                    <td><span class="badge badge-<?php echo $row['status']; ?> p-2"><?php echo ucfirst($row['status']); ?></span></td>
                                                    <td><?php echo date('d M Y', strtotime($row['created_at'])); ?></td>
                                                    <td class="text-center">
                                                        <?php if ($row['status'] === 'draft' || $row['status'] === 'failed'): ?>
                                                            <a href="send_campaign.php?id=<?php echo $row['id']; ?>" class="btn btn-sm btn-success" title="Send/Shoot Campaign">
                                                                <i class="feather icon-mail"></i>
                                                            </a>
                                                        <?php else: ?>
                                                            <span class="text-muted">-</span>
                                                        <?php endif; ?>
                                                        <a href="manage-email-logs.php?campaign_id=<?php echo $row['id']; ?>" class="btn btn-sm btn-info" title="View Logs">
                                                            <i class="feather icon-list"></i>
                                                        </a>
                                                        <a href="?delete_id=<?php echo $row['id']; ?>" class="btn btn-sm btn-danger" onclick="return confirm('Delete this campaign?');" title="Delete">
                                                            <i class="feather icon-trash-2"></i>
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endwhile; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="9" class="text-center text-muted">No campaigns yet.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- MODAL -->
    <div class="modal fade" id="campaignModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" action="">
                    <div class="modal-header">
                        <h5 class="modal-title">Create New Campaign</h5>
                        <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label class="form-label">Campaign Name <span class="red-text">*</span></label>
                            <input type="text" name="campaign_name" class="form-control" required placeholder="e.g., December Promo">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Email Template <span class="red-text">*</span></label>
                            <select name="template_id" class="form-control" required>
                                <option value="">-- Select Template --</option>
                                <?php while ($t = mysqli_fetch_assoc($templates)): ?>
                                    <option value="<?php echo $t['id']; ?>"><?php echo htmlspecialchars($t['template_name']); ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <hr>
                        <h6><i class="feather icon-users"></i> Audience Selection</h6>

                        <!-- Filter & Select All Controls -->
                        <div class="mb-2 d-flex justify-content-between align-items-center">
                            <select id="userFilter" class="form-control form-control-sm" style="width: 200px;">
                                <option value="all">Show All Users</option>
                                <option value="paid">Paid Users Only</option>
                                <option value="unpaid">Unpaid Users Only</option>
                            </select>
                            <div>
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="toggleSelectAll(true)">Select All Visible</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleSelectAll(false)">Deselect All</button>
                            </div>
                        </div>

                        <!-- User Table inside Modal -->
                        <div class="user-table-container">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="thead-light" style="position: sticky; top: 0; background: #fff; z-index: 10;">
                                    <tr>
                                        <th style="width: 40px;"><input type="checkbox" id="masterCheck" onclick="toggleSelectAll(this.checked)"></th>
                                        <th>ID</th>
                                        <th>Name</th>
                                        <th>Email</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody id="userTableBody">
                                    <?php if (mysqli_num_rows($users_result) > 0): ?>
                                        <?php while ($u = mysqli_fetch_assoc($users_result)):
                                            $status_lower = strtolower($u['payment_status'] ?? '');
                                        ?>
                                            <tr class="user-row" data-status="<?php echo $status_lower; ?>">
                                                <td>
                                                    <input type="checkbox" name="selected_users[]" value="<?php echo htmlspecialchars($u['student_id']); ?>" class="user-checkbox">
                                                </td>
                                                <td><?php echo htmlspecialchars($u['student_id']); ?></td>
                                                <td><?php echo htmlspecialchars($u['first_name']); ?></td>
                                                <td><?php echo htmlspecialchars($u['email']); ?></td>
                                                <td>
                                                    <span class="badge badge-<?php echo ($status_lower === 'paid') ? 'success' : 'warning'; ?>">
                                                        <?php echo htmlspecialchars($u['payment_status']); ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="text-center">No users found.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <small class="text-muted">Check the users you want to include. If none checked, 'Audience Filter' will be used.</small>

                        <div class="form-group mt-3">
                            <label class="form-label">Add Manual Emails (Optional)</label>
                            <textarea name="manual_emails" class="form-control" rows="2" placeholder="guest1@gmail.com, guest2@yahoo.com"></textarea>
                        </div>

                        <!-- Hidden input to store filter value if no users are manually checked -->
                        <input type="hidden" name="audience_filter" id="audience_filter_hidden" value="all">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                        <button type="submit" name="save_campaign" class="btn btn-primary"><i class="feather icon-save"></i> Save as Draft</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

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
            $('#campaignTable').DataTable({
                "order": [
                    [0, "desc"]
                ],
                "pageLength": 10
            });
        });

        function resetModal() {
            document.querySelector('#campaignModal form').reset();
            document.getElementById('masterCheck').checked = false;
        }

        // Filter Logic
        document.getElementById('userFilter').addEventListener('change', function() {
            var filter = this.value;
            document.getElementById('audience_filter_hidden').value = filter; // Save filter for backend
            var rows = document.querySelectorAll('.user-row');
            rows.forEach(function(row) {
                if (filter === 'all' || row.getAttribute('data-status') === filter) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        // Select All Logic
        function toggleSelectAll(checked) {
            var rows = document.querySelectorAll('.user-row');
            rows.forEach(function(row) {
                if (row.style.display !== 'none') {
                    row.querySelector('.user-checkbox').checked = checked;
                }
            });
            document.getElementById('masterCheck').checked = checked;
        }
    </script>
</body>

</html>