<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/account-month-summary.php';

$user = current_user();

if (!$user || $user['role'] !== 'ADMIN') {
    redirect_to('../account.php');
}

// Handle password reset
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_password') {
    header('Content-Type: application/json');
    
    $userId = (int)($_POST['user_id'] ?? 0);
    $newPassword = $_POST['new_password'] ?? '';
    
    if ($userId <= 0 || strlen($newPassword) < 6) {
        echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
        exit;
    }
    
    try {
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = db()->prepare("UPDATE users SET password_hash = :password WHERE user_id = :id");
        $stmt->execute(['password' => $hashedPassword, 'id' => $userId]);
        
        echo json_encode(['success' => true, 'message' => 'Password reset successfully']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
    }
    exit;
}

$month=account_summary_month($_GET['month']??null);
$staffUsers=$teachers=$students=[];$roles=[];
foreach(db()->query("SELECT user_id,username,email,role,created_at,last_login FROM users ORDER BY username,user_id")->fetchAll(PDO::FETCH_ASSOC) as $row){
    $row['role']=normalize_role($row['role']??'');
    $roles[(int)$row['user_id']]=$row['role'];
    if($row['role']==='TEACHER')$teachers[]=$row;
    elseif($row['role']==='STUDENT')$students[]=$row;
    else $staffUsers[]=$row;
}
$snapshot=[];$snapshotError=false;
try{
    if(!$lessonsManager)throw new RuntimeException('Scheduling module unavailable.');
    $snapshot=account_month_snapshot(db(),$lessonsManager,$month,$roles);
}catch(Throwable $e){$snapshotError=true;}
$sort=is_string($_GET['sort']??null)?$_GET['sort']:'username';
if(!in_array($sort,['username','email','created_at','classes','total','outstanding'],true))$sort='username';
$order=($_GET['order']??'ASC')==='DESC'?'DESC':'ASC';
$sortValue=static function($u,$key)use($snapshot){
    $stat=$snapshot[(int)$u['user_id']]??null;
    if($key==='classes')return count($stat['classes']??[]);
    if($key==='total')return $stat['total']??0;
    if($key==='outstanding')return ($stat['unpaid']??0)+($stat['pending']??0);
    return $u[$key]??'';
};
foreach([&$teachers,&$students,&$staffUsers] as &$group){
    usort($group,static function($a,$b)use($sort,$order,$sortValue){
        $x=$sortValue($a,$sort);$y=$sortValue($b,$sort);
        $cmp=is_numeric($x)&&is_numeric($y)?($x<=>$y):strnatcasecmp((string)$x,(string)$y);
        return ($order==='DESC'?-$cmp:$cmp)?:((int)$a['user_id']<=>(int)$b['user_id']);
    });
}
unset($group);
$money=static fn($v)=>'RM '.number_format((float)$v,2);
$renderUsers=static function(array $rows,string $groupRole)use($snapshot,$month,$sort,$order,$money){
    $operational=$groupRole!=='STAFF';$teacher=$groupRole==='TEACHER';
    $columns=['username'=>'Account','email'=>'Email'];
    if($operational)$columns+=['classes'=>'Registered classes','total'=>$teacher?'Commission total':'Monthly fees','outstanding'=>$teacher?'Awaiting payment':'Outstanding fees'];
    $columns+=['created_at'=>'Joined'];
    ?>
    <div class="directory-table-scroll"><table class="directory-table">
        <thead><tr><?php foreach($columns as $key=>$label): ?>
            <th scope="col" <?= $sort===$key?'aria-sort="'.($order==='ASC'?'ascending':'descending').'"':'' ?>><a href="?<?= e(http_build_query(['month'=>$month,'sort'=>$key,'order'=>$sort===$key&&$order==='ASC'?'DESC':'ASC'])) ?>"><?= e($label) ?> <span aria-hidden="true"><?= $sort===$key?($order==='ASC'?'↑':'↓'):'↕' ?></span></a></th>
        <?php endforeach; ?><th scope="col">Actions</th></tr></thead>
        <tbody>
        <?php foreach($rows as $u): $id=(int)$u['user_id'];$stat=$snapshot[$id]??null;$role=$u['role'];$profile='account.php?'.http_build_query(['profile_id'=>$id,'month'=>$month]); ?>
            <tr data-id="<?= $id ?>" data-username="<?= e($u['username']) ?>" data-email="<?= e((string)$u['email']) ?>" data-role="<?= e($role) ?>" data-directory-row>
                <td><a class="directory-person" href="<?= e(url_path($profile)) ?>"><span class="directory-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($u['username'],0,2))) ?></span><span><strong><?= e($u['username']) ?></strong><small><?= e(ucfirst(strtolower($role?:'Unknown'))) ?> · #<?= $id ?></small></span></a></td>
                <td class="directory-email"><?= e($u['email']?:'—') ?></td>
                <?php if($operational): ?>
                    <td><?php if($stat!==null): ?><a class="directory-number" href="<?= e(url_path($profile.'#registered-classes')) ?>"><?= count($stat['classes']) ?></a><small class="directory-sub"><?= (int)$stat['upcoming'] ?> upcoming lessons</small><?php else: ?>—<?php endif; ?></td>
                    <td><?php if($stat!==null): ?><a class="directory-number" href="<?= e(url_path(account_month_links('transactions.php',$month,$role,$id))) ?>"><?= e($money($stat['total'])) ?></a><small class="directory-sub"><?= e($money($stat['paid'])) ?> completed</small><?php if($teacher&&$stat['mixed']>0): ?><small class="directory-sub">Legacy proof review required</small><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                    <td><?php if($stat!==null): ?><strong class="directory-amount"><?= e($money($stat['unpaid']+$stat['pending'])) ?></strong><small class="directory-sub"><?= e($money($stat['pending'])) ?> pending review</small><?php else: ?>—<?php endif; ?></td>
                <?php endif; ?>
                <td class="directory-date"><?= e(substr((string)$u['created_at'],0,10)?:'—') ?></td>
                <td><div class="directory-actions"><a class="directory-action" href="<?= e(url_path($profile)) ?>">Profile</a><button type="button" class="directory-action" data-directory-edit>Edit</button><details class="directory-more"><summary aria-label="More actions for <?= e($u['username']) ?>">•••</summary><div><button type="button" data-directory-reset>Reset password</button><?php if($id!==(int)$_SESSION['user_id']): ?><button type="button" class="directory-danger" data-directory-delete>Delete account</button><?php endif; ?></div></details></div></td>
            </tr>
        <?php endforeach; ?>
        <?php if(!$rows): ?><tr><td colspan="<?= count($columns)+1 ?>" class="directory-empty">No accounts in this group.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?php
};
$pageTitle='Users';
include __DIR__.'/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/admin.css').'?v='.filemtime(__DIR__.'/../assets/css/admin.css')) ?>">
<link rel="stylesheet" href="<?= e(url_path('assets/css/user-directory.css').'?v='.filemtime(__DIR__.'/../assets/css/user-directory.css')) ?>">
<div id="notificationToast" class="toast" role="status"></div>
<section class="directory-page">
    <div class="directory-heading"><div><p class="eyebrow">MANAGE WORKSPACE</p><h1>Users</h1><p>Manage accounts, class registrations and monthly financial summaries.</p></div><button type="button" id="openCreateModal" class="directory-primary">＋ Create user</button></div>
    <div class="directory-metrics">
        <?php foreach([['Teachers',count($teachers),'users'],['Students',count($students),'user'],['Staff',count($staffUsers),'lock']] as [$label,$n,$icon]): ?>
        <div><span><?= e($label) ?> <?= psm_icon($icon) ?></span><strong><?= $n ?></strong></div>
        <?php endforeach; ?>
    </div>
    <div class="directory-toolbar">
        <label class="directory-search"><?= psm_icon('search') ?><input type="search" id="directory-search" placeholder="Search name or email" aria-label="Search accounts"></label>
        <form method="get" class="directory-month"><label for="directory-month">Summary month</label><input type="month" id="directory-month" name="month" value="<?= e($month) ?>" required><input type="hidden" name="sort" value="<?= e($sort) ?>"><input type="hidden" name="order" value="<?= e($order) ?>"><button type="submit" class="directory-action">Apply</button></form>
    </div>
    <?php if($snapshotError): ?><p class="alert error">Class or financial summaries are unavailable. Account management is still available.</p><?php endif; ?>
    <p class="directory-note">Counts include non-cancelled classes in the selected month. Fees and commissions are monthly calculated amounts, not all-time earnings. Pending proofs remain outstanding.</p>
    <?php foreach([['Teachers',$teachers,'TEACHER'],['Students',$students,'STUDENT'],['Staff',$staffUsers,'STAFF']] as [$label,$rows,$groupRole]): ?>
        <details class="directory-panel" open><summary><span><?= e($label) ?> <small data-directory-count><?= count($rows) ?></small></span><span class="directory-chevron" aria-hidden="true">⌄</span></summary>
            <?php $renderUsers($rows,$groupRole); ?>
            <p class="directory-empty" data-directory-no-match hidden>No matching accounts.</p>
        </details>
    <?php endforeach; ?>
    <a class="directory-action" href="<?= e(url_path('manage.php')) ?>">← Manage overview</a>
</section>

<!-- Account management dialogs -->
<!-- CREATE MODAL -->
<div id="createModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Create User</h2>
            <button type="button" class="close-btn" id="closeCreateModal">×</button>
        </div>
        <div id="createErrorMsg" class="error-message" style="display: none;"></div>
        <form id="createUserForm" autocomplete="off">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" required maxlength="100">
            </div>
            <div class="form-group">
                <label>Email (optional)</label>
                <input type="email" name="email" maxlength="150">
            </div>
            <div class="form-group">
                <label>Password</label>
                <input type="password" name="password" required minlength="6" autocomplete="new-password">
            </div>
            <div class="form-group">
                <label>Role</label>
                <select name="role">
                    <option value="STUDENT">Student</option>
                    <option value="TEACHER">Teacher</option>
                    <option value="ADMIN">Admin</option>
                </select>
            </div>
            <button type="submit" class="submit-btn">Create User</button>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div id="editModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Edit User</h2>
            <button type="button" class="close-btn" id="closeEditModal">×</button>
        </div>
        <div id="editErrorMsg" class="error-message" style="display: none;"></div>
        <form id="editUserForm">
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" id="edit_username" required>
            </div>
            <div class="form-group">
                <label>Email</label>
                <input type="email" name="email" id="edit_email">
            </div>
            <div class="form-group">
                <label>Role</label>
                <select name="role" id="edit_role">
                    <option value="STUDENT">Student</option>
                    <option value="TEACHER">Teacher</option>
                    <option value="ADMIN">Admin</option>
                </select>
            </div>
            <button type="submit" class="submit-btn">Update User</button>
        </form>
    </div>
</div>

<!-- RESET PASSWORD MODAL -->
<div id="resetPasswordModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Reset Password</h2>
            <button type="button" class="close-btn" id="closeResetModal">×</button>
        </div>
        <div id="resetErrorMsg" class="error-message" style="display: none;"></div>
        <form id="resetPasswordForm">
            <input type="hidden" name="user_id" id="reset_user_id">
            <div class="form-group">
                <label>Username</label>
                <input type="text" id="reset_username" readonly>
            </div>
            <div class="form-group">
                <label>New Password (min 6 characters)</label>
                <input type="password" name="new_password" id="reset_password" required>
            </div>
            <div class="form-group">
                <label>Confirm Password</label>
                <input type="password" id="confirm_password" required>
            </div>
            <button type="submit" class="submit-btn">Reset Password</button>
        </form>
    </div>
</div>

<!-- DELETE MODAL -->
<div id="deleteModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Delete User</h2>
            <button type="button" class="close-btn" id="closeDeleteModal">×</button>
        </div>
        <div id="deleteErrorMsg" class="error-message" style="display: none;"></div>
        <div class="delete-box">
            <div class="delete-icon">⚠️</div>
            <div class="delete-title">Delete User?</div>
            <div class="delete-text">This action cannot be undone.</div>
            <input type="hidden" id="delete_user_id">
            <div class="modal-actions">
                <button class="btn-cancel" type="button" id="cancelDeleteBtn">Cancel</button>
                <button class="btn-danger" type="button" id="confirmDeleteBtn">Yes, Delete</button>
            </div>
        </div>
    </div>
</div>

<script>

function openModal(modal) {
    modal.classList.add('show');
    document.body.classList.add('modal-open');
}

function closeModal(modal) {
    modal.classList.remove('show');
    document.body.classList.remove('modal-open');
}

// Get modal elements
const createModal = document.getElementById('createModal');
const editModal = document.getElementById('editModal');
const resetModal = document.getElementById('resetPasswordModal');
const deleteModal = document.getElementById('deleteModal');

function closeAll() {
    if (createModal) closeModal(createModal);
    if (editModal) closeModal(editModal);
    if (resetModal) closeModal(resetModal);
    if (deleteModal) closeModal(deleteModal);
}

// Open create modal
document.getElementById('openCreateModal')?.addEventListener('click', () => {
    clearModalError('create');
    openModal(createModal);
});

// Close buttons
document.getElementById('closeCreateModal')?.addEventListener('click', () => closeModal(createModal));
document.getElementById('closeEditModal')?.addEventListener('click', () => closeModal(editModal));
document.getElementById('closeResetModal')?.addEventListener('click', () => closeModal(resetModal));
document.getElementById('closeDeleteModal')?.addEventListener('click', () => closeModal(deleteModal));
document.getElementById('cancelDeleteBtn')?.addEventListener('click', () => closeModal(deleteModal));

// Click outside to close
[createModal, editModal, resetModal, deleteModal].forEach(modal => {
    if (modal) {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeModal(modal);
        });
    }
});

// Escape key to close
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeAll();
        document.querySelectorAll('.directory-more[open]').forEach(menu=>menu.open=false);
    }
});

// Toast notification
function showNotification(message, type = 'success') {
    const toast = document.getElementById('notificationToast');
    toast.textContent = message;
    toast.style.background = type === 'success' ? '#10b981' : '#ef4444';
    toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 3000);
}

function showModalError(modalId, message) {
    const errorDiv = document.getElementById(modalId + 'ErrorMsg');
    if (errorDiv) {
        errorDiv.textContent = message;
        errorDiv.style.display = 'block';
        setTimeout(() => errorDiv.style.display = 'none', 5000);
    }
}

function clearModalError(modalId) {
    const errorDiv = document.getElementById(modalId + 'ErrorMsg');
    if (errorDiv) {
        errorDiv.style.display = 'none';
        errorDiv.textContent = '';
    }
}

function setButtonLoading(button, isLoading) {
    if (isLoading) {
        button.originalText = button.textContent;
        button.textContent = 'Processing...';
        button.disabled = true;
    } else {
        button.textContent = button.originalText || button.textContent;
        button.disabled = false;
    }
}

// Create user
document.getElementById('createUserForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = e.target.querySelector('button[type="submit"]');
    clearModalError('create');
    setButtonLoading(submitBtn, true);
    
    try {
        const response = await fetch('user_create.php', {
            method: 'POST',
            body: new FormData(e.target)
        });
        const data = await response.json();
        
        if (data.success) {
            showNotification('User created successfully!', 'success');
            setTimeout(() => window.location.reload(), 1000);
        } else {
            showModalError('create', data.message || 'Failed to create user');
            setButtonLoading(submitBtn, false);
        }
    } catch (error) {
        showModalError('create', 'Network error: ' + error.message);
        setButtonLoading(submitBtn, false);
    }
});

// Edit user
document.getElementById('editUserForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = e.target.querySelector('button[type="submit"]');
    clearModalError('edit');
    setButtonLoading(submitBtn, true);
    
    try {
        const response = await fetch('user_edit.php', {
            method: 'POST',
            body: new FormData(e.target)
        });
        const data = await response.json();
        
        if (data.success) {
            showNotification('User updated successfully!', 'success');
            setTimeout(() => window.location.reload(), 1000);
        } else {
            showModalError('edit', data.message || 'Failed to update user');
            setButtonLoading(submitBtn, false);
        }
    } catch (error) {
        showModalError('edit', 'Network error: ' + error.message);
        setButtonLoading(submitBtn, false);
    }
});

// Reset password
document.getElementById('resetPasswordForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const newPassword = document.getElementById('reset_password').value;
    const confirmPassword = document.getElementById('confirm_password').value;
    
    if (newPassword !== confirmPassword) {
        showModalError('reset', 'Passwords do not match!');
        return;
    }
    
    if (newPassword.length < 6) {
        showModalError('reset', 'Password must be at least 6 characters!');
        return;
    }
    
    const submitBtn = e.target.querySelector('button[type="submit"]');
    clearModalError('reset');
    setButtonLoading(submitBtn, true);
    
    try {
        const formData = new FormData();
        formData.append('action', 'reset_password');
        formData.append('user_id', document.getElementById('reset_user_id').value);
        formData.append('new_password', newPassword);
        
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: formData
        });
        const data = await response.json();
        
        if (data.success) {
            setButtonLoading(submitBtn, false);
            showNotification('Password reset successfully!', 'success');
            closeModal(resetModal);
        } else {
            showModalError('reset', data.message || 'Failed to reset password');
            setButtonLoading(submitBtn, false);
        }
    } catch (error) {
        showModalError('reset', 'Network error: ' + error.message);
        setButtonLoading(submitBtn, false);
    }
});

// Delete user
document.getElementById('confirmDeleteBtn')?.addEventListener('click', async () => {
    const id = document.getElementById('delete_user_id').value;
    const btn = document.getElementById('confirmDeleteBtn');
    const originalText = btn.textContent;
    
    btn.textContent = 'Deleting...';
    btn.disabled = true;
    
    try {
        const response = await fetch(`user_delete.php?id=${id}`);
        const data = await response.json();
        
        if (data.success) {
            showNotification('User deleted successfully!', 'success');
            setTimeout(() => window.location.reload(), 1000);
        } else {
            showModalError('delete', data.message || 'Failed to delete user');
            btn.textContent = originalText;
            btn.disabled = false;
        }
    } catch (error) {
        showModalError('delete', 'Network error: ' + error.message);
        btn.textContent = originalText;
        btn.disabled = false;
    }
});

// View user info overlay
window.openEdit = function(id, username, email, role) {
    document.getElementById('edit_user_id').value = id;
    document.getElementById('edit_username').value = username;
    document.getElementById('edit_email').value = email;
    document.getElementById('edit_role').value = role;
    clearModalError('edit');
    openModal(editModal);
};

window.openResetPassword = function(id, username) {
    document.getElementById('reset_user_id').value = id;
    document.getElementById('reset_username').value = username;
    setButtonLoading(document.querySelector('#resetPasswordForm button[type=submit]'),false);
    document.getElementById('reset_password').value = '';
    document.getElementById('confirm_password').value = '';
    clearModalError('reset');
    openModal(resetModal);
};

window.openDelete = function(id) {
    document.getElementById('delete_user_id').value = id;
    clearModalError('delete');
    openModal(deleteModal);
};

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

document.querySelectorAll('[data-directory-row]').forEach(row=>{
    row.querySelector('[data-directory-edit]')?.addEventListener('click',()=>openEdit(row.dataset.id,row.dataset.username,row.dataset.email,row.dataset.role));
    row.querySelector('[data-directory-reset]')?.addEventListener('click',()=>{row.querySelector('details').open=false;openResetPassword(row.dataset.id,row.dataset.username);});
    row.querySelector('[data-directory-delete]')?.addEventListener('click',()=>{row.querySelector('details').open=false;openDelete(row.dataset.id);});
});
const directorySearch=document.getElementById('directory-search');
directorySearch?.addEventListener('input',()=>{
    const query=directorySearch.value.trim().toLowerCase();
    document.querySelectorAll('.directory-panel').forEach(panel=>{
        let visible=0;
        const rows=panel.querySelectorAll('[data-directory-row]');
        rows.forEach(row=>{row.hidden=!(row.dataset.username+' '+row.dataset.email+' '+row.dataset.id).toLowerCase().includes(query);if(!row.hidden)visible++;});
        panel.querySelector('[data-directory-count]').textContent=visible;
        panel.querySelector('[data-directory-no-match]').hidden=visible>0||rows.length===0;
        if(query&&visible)panel.open=true;
    });
});
</script>
<?php include __DIR__.'/../includes/footer.php'; ?>