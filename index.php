<?php
require_once __DIR__ . '/config.php';

$page = $_GET['page'] ?? (current_user() ? 'dashboard' : 'login');
$publicPages = ['login', 'register', 'forgot', 'reset'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'register') {
            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                throw new RuntimeException('Enter a name, valid email, and password of at least 10 characters.');
            }
            $stmt = db()->prepare("INSERT INTO users (name,email,password_hash,role,is_active) VALUES (?,?,?,'user',1)");
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $uid = (int)db()->lastInsertId();
            seed_user_categories($uid);
            session_regenerate_id(true);
            $_SESSION['user'] = ['id'=>$uid, 'name'=>$name, 'email'=>$email, 'role'=>'user', 'is_active'=>1];
            log_activity('registration', 'New user registered');
            flash('Your account has been created. Welcome!');
            redirect();
        }

        if ($action === 'forgot_password') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $q = db()->prepare("SELECT id,name,email FROM users WHERE email=? AND is_active=1 LIMIT 1");
                $q->execute([$email]); $account = $q->fetch();
                if ($account) {
                    $token = bin2hex(random_bytes(32));
                    $hash = hash('sha256', $token);
                    db()->prepare("INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))")->execute([$account['id'],$hash]);
                    $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\\\');
                    $link = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $base . '/index.php?page=reset&token=' . urlencode($token);
                    $subject = 'MyFinance password reset';
                    $body = "Hello {$account['name']},\\n\\nUse this link within one hour to reset your password:\\n{$link}\\n\\nIf you did not request this, ignore this email.";
                    @mail($account['email'], $subject, $body, "From: no-reply@" . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
                }
            }
            flash('If an active account matches that email, a password reset link has been sent. Check your email.');
            redirect('index.php?page=forgot');
        }

        if ($action === 'reset_password') {
            $token = (string)($_POST['token'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            if (strlen($password) < 10) throw new RuntimeException('Use a password with at least 10 characters.');
            $hash = hash('sha256', $token);
            $q = db()->prepare("SELECT id,user_id FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW() LIMIT 1");
            $q->execute([$hash]); $reset = $q->fetch();
            if (!$reset) throw new RuntimeException('This reset link is invalid or expired. Request a new one.');
            db()->beginTransaction();
            db()->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($password,PASSWORD_DEFAULT),$reset['user_id']]);
            db()->prepare("UPDATE password_resets SET used_at=NOW() WHERE id=?")->execute([$reset['id']]);
            db()->commit();
            log_activity('password_reset', 'Password reset completed');
            flash('Your password has been changed. Please sign in.');
            redirect('index.php?page=login');
        }

        if ($action === 'login') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            $stmt = db()->prepare("SELECT id,name,email,password_hash,role,is_active FROM users WHERE email=? LIMIT 1");
            $stmt->execute([$email]);
            $u = $stmt->fetch();
            if (!$u || !password_verify($password, $u['password_hash'])) {
                throw new RuntimeException('Incorrect email or password.');
            }
            if (!(int)$u['is_active']) throw new RuntimeException('This account is inactive. Contact the administrator.');
            session_regenerate_id(true);
            unset($u['password_hash']);
            $_SESSION['user'] = $u;
            flash('Welcome back, ' . $u['name'] . '!');
            redirect();
        }

        if ($action === 'logout') {
            session_destroy();
            redirect('index.php?page=login');
        }

        $user = require_login();
        $uid = (int)$user['id'];

        if ($action === 'add_income' || $action === 'add_expense') {
            $type = $action === 'add_income' ? 'income' : 'expense';
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $date = $_POST['transaction_date'] ?? date('Y-m-d');
            $description = trim($_POST['description'] ?? '');
            $payment = trim($_POST['payment_method'] ?? 'Cash');
            if ($categoryId < 1 || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new RuntimeException('Please provide a category, valid date, and amount greater than zero.');
            }
            $check = db()->prepare("SELECT id FROM categories WHERE id=? AND user_id=? AND type=?");
            $check->execute([$categoryId, $uid, $type]);
            if (!$check->fetch()) throw new RuntimeException('Invalid category selected.');
            $table = $type === 'income' ? 'income' : 'expenses';
            $stmt = db()->prepare("INSERT INTO {$table} (user_id,category_id,amount,transaction_date,description,payment_method) VALUES (?,?,?,?,?,?)");
            $stmt->execute([$uid,$categoryId,$amount,$date,$description,$payment]);
            flash(ucfirst($type) . ' recorded successfully.');
            redirect('index.php?page=' . ($type === 'income' ? 'income' : 'expenses'));
        }

        if ($action === 'delete_transaction') {
            $type = $_POST['type'] ?? '';
            $id = (int)($_POST['id'] ?? 0);
            if (!in_array($type, ['income','expense'], true)) throw new RuntimeException('Invalid transaction type.');
            $table = $type === 'income' ? 'income' : 'expenses';
            $stmt = db()->prepare("DELETE FROM {$table} WHERE id=? AND user_id=?");
            $stmt->execute([$id,$uid]);
            flash('Transaction deleted.');
            redirect('index.php?page=' . ($type === 'income' ? 'income' : 'expenses'));
        }

        if ($action === 'save_budget') {
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $month = $_POST['budget_month'] ?? date('Y-m');
            if ($categoryId < 1 || $amount <= 0 || !preg_match('/^\d{4}-\d{2}$/', $month)) {
                throw new RuntimeException('Enter a category, month, and budget amount greater than zero.');
            }
            $check = db()->prepare("SELECT id FROM categories WHERE id=? AND user_id=? AND type='expense'");
            $check->execute([$categoryId,$uid]);
            if (!$check->fetch()) throw new RuntimeException('Invalid expense category.');
            $stmt = db()->prepare("INSERT INTO budgets (user_id,category_id,amount,budget_month) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE amount=VALUES(amount)");
            $stmt->execute([$uid,$categoryId,$amount,$month]);
            flash('Budget saved.');
            redirect('index.php?page=budgets');
        }

        if ($action === 'add_goal') {
            $title = trim($_POST['title'] ?? '');
            $target = (float)($_POST['target_amount'] ?? 0);
            $date = $_POST['target_date'] ?? null;
            if ($title === '' || $target <= 0) throw new RuntimeException('Enter a goal name and target amount.');
            $stmt = db()->prepare("INSERT INTO savings_goals (user_id,title,target_amount,target_date) VALUES (?,?,?,?)");
            $stmt->execute([$uid,$title,$target,$date ?: null]);
            flash('Savings goal created.');
            redirect('index.php?page=savings');
        }

        if ($action === 'add_saving') {
            $goalId = (int)($_POST['goal_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $date = $_POST['transaction_date'] ?? date('Y-m-d');
            $note = trim($_POST['note'] ?? '');
            $check = db()->prepare("SELECT id FROM savings_goals WHERE id=? AND user_id=?");
            $check->execute([$goalId,$uid]);
            if (!$check->fetch() || $amount <= 0) throw new RuntimeException('Choose a valid goal and enter an amount greater than zero.');
            $stmt = db()->prepare("INSERT INTO savings_transactions (user_id,goal_id,amount,transaction_date,note) VALUES (?,?,?,?,?)");
            $stmt->execute([$uid,$goalId,$amount,$date,$note]);
            flash('Savings contribution recorded.');
            redirect('index.php?page=savings');
        }

        if (str_starts_with($action, 'admin_')) {
            require_admin();
            if ($action === 'admin_toggle_user') {
                $targetId = (int)($_POST['user_id'] ?? 0);
                if ($targetId === $uid) throw new RuntimeException('You cannot deactivate your own account.');
                $stmt = db()->prepare("UPDATE users SET is_active = IF(is_active=1,0,1) WHERE id=? AND role='user'");
                $stmt->execute([$targetId]);
                log_activity('admin_user_status', 'Changed status for user ID ' . $targetId);
                flash('User account status updated.'); redirect('index.php?page=admin');
            }
            if ($action === 'admin_category_save') {
                $type=$_POST['type'] ?? ''; $name=trim($_POST['name'] ?? '');
                if (!in_array($type,['income','expense'],true) || $name==='' || mb_strlen($name)>80) throw new RuntimeException('Enter a valid category name and type.');
                db()->prepare("INSERT INTO category_templates(type,name,is_active) VALUES(?,?,1)")->execute([$type,$name]);
                // Add the new category to every existing user's personal category list.
                db()->prepare("INSERT IGNORE INTO categories(user_id,type,name) SELECT id,?,? FROM users WHERE role='user'")->execute([$type,$name]);
                log_activity('admin_category_added', $type . ': ' . $name);
                flash('Category added to the system.'); redirect('index.php?page=admin-categories');
            }
            if ($action === 'admin_category_toggle') {
                $id=(int)($_POST['category_id'] ?? 0);
                $q=db()->prepare("SELECT type,name,is_active FROM category_templates WHERE id=?"); $q->execute([$id]); $cat=$q->fetch();
                if (!$cat) throw new RuntimeException('Category not found.');
                db()->prepare("UPDATE category_templates SET is_active=1-is_active WHERE id=?")->execute([$id]);
                log_activity('admin_category_status', $cat['type'] . ': ' . $cat['name']);
                flash('Category status updated.'); redirect('index.php?page=admin-categories');
            }
            if ($action === 'admin_db_maintenance') {
                $tables = db()->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $table) {
                    $safe = str_replace('`','``',$table);
                    db()->query("OPTIMIZE TABLE `{$safe}`");
                }
                log_activity('database_maintenance', 'Administrator optimized database tables');
                flash('Database table optimization completed.'); redirect('index.php?page=admin-maintenance');
            }
            if ($action === 'admin_setting_save') {
                $siteName=trim($_POST['site_name'] ?? 'MyFinance');
                if ($siteName==='') throw new RuntimeException('System name cannot be empty.');
                db()->prepare("INSERT INTO system_settings(setting_key,setting_value) VALUES('site_name',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$siteName]);
                log_activity('admin_settings', 'Updated system settings');
                flash('System settings saved.'); redirect('index.php?page=admin-settings');
            }
        }

        throw new RuntimeException('Unknown action.');
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') flash('That email address may already be registered.', 'error');
        else flash('A database error occurred. Check your input and database setup.', 'error');
        redirect('index.php?page=' . ($page ?: 'dashboard'));
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('index.php?page=' . ($page ?: 'dashboard'));
    }
}

function seed_user_categories(int $uid): void {
    $templates = db()->query("SELECT type,name FROM category_templates WHERE is_active=1")->fetchAll();
    if (!$templates) {
        $templates = [];
        foreach (['income'=>['Salary','Business income','Allowance','Freelance','Gift','Other income'],
                  'expense'=>['Food','Transport','Rent','Education','Healthcare','Utilities','Entertainment','Other expenses']] as $type=>$names) {
            foreach ($names as $name) $templates[] = ['type'=>$type,'name'=>$name];
        }
    }
    $stmt = db()->prepare("INSERT IGNORE INTO categories (user_id,type,name) VALUES (?,?,?)");
    foreach ($templates as $item) $stmt->execute([$uid,$item['type'],$item['name']]);
}

$user = current_user();
if ($user && !in_array($page, $publicPages, true)) $user = require_login();
if (!$user && !in_array($page, $publicPages, true)) redirect('index.php?page=login');
if ($user && in_array($page, $publicPages, true)) redirect();
if (str_starts_with($page, 'admin')) require_admin();

$flash = get_flash();
$uid = $user ? (int)$user['id'] : 0;

function total_for(string $table, int $uid, string $start = '', string $end = ''): float {
    $sql = "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE user_id=?";
    $params = [$uid];
    if ($start !== '') { $sql .= " AND transaction_date >= ?"; $params[] = $start; }
    if ($end !== '') { $sql .= " AND transaction_date <= ?"; $params[] = $end; }
    $s = db()->prepare($sql); $s->execute($params);
    return (float)$s->fetchColumn();
}

function layout_header(string $title, ?array $user, ?array $flash): void { ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($title)?> | MyFinance</title><link rel="stylesheet" href="assets/style.css"></head><body>
<?php if ($user): ?><aside class="sidebar"><a class="brand" href="index.php">MyFinance<span>.</span></a><div class="userbox"><?=e($user['name'])?><small><?=e(ucfirst($user['role']))?></small></div>
<nav><a href="index.php">Dashboard</a><a href="index.php?page=income">Income</a><a href="index.php?page=expenses">Expenses</a><a href="index.php?page=budgets">Budgets</a><a href="index.php?page=savings">Savings goals</a><a href="index.php?page=reports">Reports</a><?php if ($user['role']==='admin'): ?><a href="index.php?page=admin">Admin dashboard</a><a href="index.php?page=admin-categories">Categories</a><a href="index.php?page=admin-activities">Activity logs</a><a href="index.php?page=admin-settings">Settings</a><a href="index.php?page=admin-maintenance">Maintenance</a><a href="backup.php">Database backup</a><?php endif; ?></nav>
<form method="post" class="logout"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="logout"><button class="btn btn-light full">Sign out</button></form></aside><?php endif; ?>
<main class="<?= $user ? 'main' : 'auth-main' ?>">
<?php if ($flash): ?><div class="alert <?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif; ?>
<?php }
function layout_footer(): void { ?></main></body></html><?php }

if (!$user) {
    layout_header($page === 'register' ? 'Create account' : ($page==='forgot'?'Forgot password':($page==='reset'?'Reset password':'Sign in')), null, $flash);
    if ($page === 'register'): ?>
    <section class="auth-card"><div class="brand dark">MyFinance<span>.</span></div><h1>Create your account</h1><p class="muted">Start managing your money with confidence.</p>
    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="register">
    <label>Full name<input name="name" required maxlength="120"></label><label>Email address<input type="email" name="email" required></label><label>Password<input type="password" name="password" minlength="10" required></label><button class="btn full">Create account</button></form>
    <p class="muted center">Already registered? <a href="index.php?page=login">Sign in</a></p></section>
    <?php elseif ($page === 'forgot'): ?>
    <section class="auth-card"><div class="brand dark">MyFinance<span>.</span></div><h1>Forgot password?</h1><p class="muted">Enter your account email. If it exists, we'll send a one-hour reset link.</p>
    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="forgot_password"><label>Email address<input type="email" name="email" required></label><button class="btn full">Send reset link</button></form>
    <p class="muted center"><a href="index.php?page=login">Back to sign in</a></p></section>
    <?php elseif ($page === 'reset'): ?>
    <section class="auth-card"><div class="brand dark">MyFinance<span>.</span></div><h1>Set a new password</h1>
    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="token" value="<?=e($_GET['token'] ?? '')?>"><label>New password<input type="password" name="password" minlength="10" required></label><button class="btn full">Reset password</button></form></section>
    <?php else: ?>
    <section class="auth-card"><div class="brand dark">MyFinance<span>.</span></div><h1>Welcome back</h1><p class="muted">Sign in to view your personal finances.</p>
    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="login">
    <label>Email address<input type="email" name="email" required></label><label>Password<input type="password" name="password" required></label><button class="btn full">Sign in</button></form>
    <p class="muted center"><a href="index.php?page=forgot">Forgot password?</a></p><p class="muted center">New here? <a href="index.php?page=register">Create an account</a></p></section>
    <?php endif;
    layout_footer(); exit;
}

layout_header(ucfirst($page), $user, $flash);

if ($page === 'dashboard') {
    $income = total_for('income',$uid);
    $expenses = total_for('expenses',$uid);
    $monthStart = date('Y-m-01'); $monthEnd = date('Y-m-t');
    $monthIncome = total_for('income',$uid,$monthStart,$monthEnd);
    $monthExpenses = total_for('expenses',$uid,$monthStart,$monthEnd);
    $s = db()->prepare("SELECT COALESCE(SUM(st.amount),0) FROM savings_transactions st WHERE st.user_id=?"); $s->execute([$uid]); $saved=(float)$s->fetchColumn();
    $s = db()->prepare("SELECT i.id,i.amount,i.transaction_date,i.description,c.name category,'Income' type FROM income i JOIN categories c ON c.id=i.category_id WHERE i.user_id=? UNION ALL SELECT x.id,x.amount,x.transaction_date,x.description,c.name category,'Expense' type FROM expenses x JOIN categories c ON c.id=x.category_id WHERE x.user_id=? ORDER BY transaction_date DESC LIMIT 8");
    $s->execute([$uid,$uid]); $recent=$s->fetchAll();
    $s = db()->prepare("SELECT b.amount,c.name,COALESCE((SELECT SUM(x.amount) FROM expenses x WHERE x.user_id=b.user_id AND x.category_id=b.category_id AND DATE_FORMAT(x.transaction_date,'%Y-%m')=b.budget_month),0) spent FROM budgets b JOIN categories c ON c.id=b.category_id WHERE b.user_id=? AND b.budget_month=? ORDER BY c.name");
    $s->execute([$uid,date('Y-m')]); $budgetRows=$s->fetchAll();
    ?>
    <div class="topbar"><div><p class="eyebrow">OVERVIEW</p><h1>Good <?=date('H')<12?'morning':(date('H')<18?'afternoon':'evening')?>, <?=e($user['name'])?></h1><p class="muted">Here is your financial summary.</p></div><span class="date-pill"><?=date('F Y')?></span></div>
    <div class="cards four"><div class="stat"><span>Total income</span><strong><?=money($income)?></strong><small>All recorded income</small></div><div class="stat"><span>Total expenses</span><strong><?=money($expenses)?></strong><small>All recorded expenses</small></div><div class="stat"><span>Available balance</span><strong><?=money($income-$expenses)?></strong><small>Income minus expenses</small></div><div class="stat"><span>Total savings</span><strong><?=money($saved)?></strong><small>Recorded contributions</small></div></div>
    <div class="cards two"><section class="panel"><div class="panel-head"><h2>This month</h2><span class="muted"><?=date('F Y')?></span></div><div class="metric-line"><span>Income</span><b class="positive"><?=money($monthIncome)?></b></div><div class="metric-line"><span>Expenses</span><b class="negative"><?=money($monthExpenses)?></b></div><div class="metric-line"><span>Net cash flow</span><b><?=money($monthIncome-$monthExpenses)?></b></div><div class="bar"><i style="width:<?=($monthIncome>0?min(100,($monthExpenses/$monthIncome)*100):0)?>%"></i></div><small class="muted">Monthly expenses as a share of monthly income</small></section>
    <section class="panel"><div class="panel-head"><h2>Current month budgets</h2><a href="index.php?page=budgets">Manage</a></div><?php if (!$budgetRows): ?><p class="empty">No budgets set for this month.</p><?php else: foreach($budgetRows as $b): $pct=$b['amount']>0?min(100,((float)$b['spent']/(float)$b['amount'])*100):0; ?><div class="budget-row"><div class="between"><b><?=e($b['name'])?></b><small><?=money($b['spent'])?> / <?=money($b['amount'])?></small></div><div class="bar"><i class="<?=$pct>=100?'over':''?>" style="width:<?=$pct?>%"></i></div><small class="<?=$pct>=100?'negative':'muted'?>"><?=money((float)$b['amount']-(float)$b['spent'])?> remaining</small></div><?php endforeach; endif; ?></section></div>
    <section class="panel"><div class="panel-head"><h2>Recent transactions</h2><a href="index.php?page=reports">View reports</a></div><?php if (!$recent): ?><p class="empty">No transactions yet. Add your first income or expense.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Date</th><th>Type</th><th>Category</th><th>Description</th><th class="right">Amount</th></tr></thead><tbody><?php foreach($recent as $r): ?><tr><td><?=e($r['transaction_date'])?></td><td><span class="tag <?=$r['type']==='Income'?'green':'orange'?>"><?=e($r['type'])?></span></td><td><?=e($r['category'])?></td><td><?=e($r['description'])?></td><td class="right"><?=money($r['amount'])?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
} elseif ($page === 'income' || $page === 'expenses') {
    $type=$page==='income'?'income':'expense'; $table=$type==='income'?'income':'expenses';
    $cats=user_categories($uid,$type);
    $s=db()->prepare("SELECT t.*,c.name category FROM {$table} t JOIN categories c ON c.id=t.category_id WHERE t.user_id=? ORDER BY t.transaction_date DESC,t.id DESC");
    $s->execute([$uid]); $rows=$s->fetchAll();
    ?>
    <div class="topbar"><div><p class="eyebrow">TRANSACTIONS</p><h1><?=ucfirst($page)?></h1><p class="muted">Record and review your <?=e($page)?>.</p></div></div>
    <div class="cards two"><section class="panel"><h2>Add <?=e(rtrim($page,'s'))?></h2><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_<?=$type?>">
    <label>Category<select name="category_id" required><option value="">Select category</option><?php foreach($cats as $c): ?><option value="<?=$c['id']?>"><?=e($c['name'])?></option><?php endforeach; ?></select></label>
    <label>Amount (RWF)<input type="number" name="amount" min="1" step="1" required></label><label>Date<input type="date" name="transaction_date" value="<?=date('Y-m-d')?>" required></label>
    <label>Payment method<select name="payment_method"><option>Cash</option><option>Bank</option><option>Mobile Money</option><option>Card</option><option>Other</option></select></label>
    <label>Description<input name="description" maxlength="255" placeholder="Optional details"></label><button class="btn">Save <?=e(rtrim($page,'s'))?></button></form></section>
    <section class="panel"><h2>Quick summary</h2><div class="stat-inline"><span>Total recorded <?=e($page)?></span><b><?=money(array_sum(array_column($rows,'amount')))?></b></div><p class="muted">All records are private to your account. You can remove an incorrect transaction from the list.</p></section></div>
    <section class="panel"><h2><?=ucfirst($page)?> history</h2><?php if(!$rows): ?><p class="empty">No records found.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Payment</th><th class="right">Amount</th><th></th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><td><?=e($r['transaction_date'])?></td><td><?=e($r['category'])?></td><td><?=e($r['description'])?></td><td><?=e($r['payment_method'])?></td><td class="right"><?=money($r['amount'])?></td><td><form method="post" onsubmit="return confirm('Delete this record?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_transaction"><input type="hidden" name="type" value="<?=$type?>"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="link danger">Delete</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
} elseif ($page === 'budgets') {
    $cats=user_categories($uid,'expense');
    $s=db()->prepare("SELECT b.*,c.name,COALESCE((SELECT SUM(x.amount) FROM expenses x WHERE x.user_id=b.user_id AND x.category_id=b.category_id AND DATE_FORMAT(x.transaction_date,'%Y-%m')=b.budget_month),0) spent FROM budgets b JOIN categories c ON c.id=b.category_id WHERE b.user_id=? ORDER BY b.budget_month DESC,c.name");
    $s->execute([$uid]); $rows=$s->fetchAll();
    ?>
    <div class="topbar"><div><p class="eyebrow">PLANNING</p><h1>Budgets</h1><p class="muted">Set a monthly spending limit for each expense category.</p></div></div>
    <div class="cards two"><section class="panel"><h2>Create or update budget</h2><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save_budget"><label>Expense category<select name="category_id" required><option value="">Select category</option><?php foreach($cats as $c): ?><option value="<?=$c['id']?>"><?=e($c['name'])?></option><?php endforeach; ?></select></label><label>Monthly limit (RWF)<input type="number" min="1" step="1" name="amount" required></label><label>Budget month<input type="month" name="budget_month" value="<?=date('Y-m')?>" required></label><button class="btn">Save budget</button></form></section><section class="panel"><h2>How budgets work</h2><p class="muted">Choose a category and a month. The system compares expenses in that category with your limit and calculates the remaining amount automatically. Saving the same category and month again updates the limit.</p></section></div>
    <section class="panel"><h2>Budget overview</h2><?php if(!$rows): ?><p class="empty">No budgets created yet.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Month</th><th>Category</th><th>Limit</th><th>Spent</th><th>Remaining</th><th>Progress</th></tr></thead><tbody><?php foreach($rows as $r): $pct=$r['amount']>0?min(100,((float)$r['spent']/(float)$r['amount'])*100):0; ?><tr><td><?=e($r['budget_month'])?></td><td><?=e($r['name'])?></td><td><?=money($r['amount'])?></td><td><?=money($r['spent'])?></td><td class="<?=((float)$r['spent']>(float)$r['amount'])?'negative':'positive'?>"><?=money((float)$r['amount']-(float)$r['spent'])?></td><td><div class="bar smallbar"><i class="<?=$pct>=100?'over':''?>" style="width:<?=$pct?>%"></i></div><?=number_format($pct,1)?>%</td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
} elseif ($page === 'savings') {
    $s=db()->prepare("SELECT g.*,COALESCE((SELECT SUM(t.amount) FROM savings_transactions t WHERE t.goal_id=g.id AND t.user_id=g.user_id),0) saved FROM savings_goals g WHERE g.user_id=? ORDER BY g.created_at DESC");
    $s->execute([$uid]); $goals=$s->fetchAll();
    ?>
    <div class="topbar"><div><p class="eyebrow">YOUR FUTURE</p><h1>Savings goals</h1><p class="muted">Create a target and track each contribution.</p></div></div>
    <div class="cards two"><section class="panel"><h2>Create savings goal</h2><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_goal"><label>Goal name<input name="title" required placeholder="e.g. Emergency fund"></label><label>Target amount (RWF)<input type="number" name="target_amount" min="1" required></label><label>Target date (optional)<input type="date" name="target_date"></label><button class="btn">Create goal</button></form></section>
    <section class="panel"><h2>Add savings contribution</h2><?php if(!$goals): ?><p class="empty">Create a goal first.</p><?php else: ?><form method="post" class="stack"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_saving"><label>Choose goal<select name="goal_id" required><?php foreach($goals as $g): ?><option value="<?=$g['id']?>"><?=e($g['title'])?></option><?php endforeach; ?></select></label><label>Amount (RWF)<input type="number" name="amount" min="1" required></label><label>Date<input type="date" name="transaction_date" value="<?=date('Y-m-d')?>" required></label><label>Note<input name="note" maxlength="255"></label><button class="btn">Record contribution</button></form><?php endif; ?></section></div>
    <section class="panel"><h2>Your goals</h2><?php if(!$goals): ?><p class="empty">No savings goals yet.</p><?php else: ?><div class="goal-grid"><?php foreach($goals as $g): $pct=$g['target_amount']>0?min(100,((float)$g['saved']/(float)$g['target_amount'])*100):0; ?><div class="goal-card"><div class="between"><b><?=e($g['title'])?></b><span class="tag blue"><?=number_format($pct,0)?>%</span></div><h3><?=money($g['saved'])?></h3><p class="muted">of <?=money($g['target_amount'])?></p><div class="bar"><i style="width:<?=$pct?>%"></i></div><small class="muted"><?=money(max(0,(float)$g['target_amount']-(float)$g['saved']))?> remaining · Target <?=e($g['target_date'] ?: 'Not set')?></small></div><?php endforeach; ?></div><?php endif; ?></section>
    <?php
} elseif ($page === 'reports') {
    $start=$_GET['start'] ?? date('Y-m-01'); $end=$_GET['end'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$end) || $start>$end) { $start=date('Y-m-01'); $end=date('Y-m-d'); }
    $inc=total_for('income',$uid,$start,$end); $exp=total_for('expenses',$uid,$start,$end);
    $s=db()->prepare("SELECT c.name,SUM(e.amount) total FROM expenses e JOIN categories c ON c.id=e.category_id WHERE e.user_id=? AND e.transaction_date BETWEEN ? AND ? GROUP BY c.id,c.name ORDER BY total DESC");
    $s->execute([$uid,$start,$end]); $byCategory=$s->fetchAll();
    $s=db()->prepare("SELECT transaction_date,'Income' type,c.name category,amount,description FROM income i JOIN categories c ON c.id=i.category_id WHERE i.user_id=? AND transaction_date BETWEEN ? AND ? UNION ALL SELECT transaction_date,'Expense',c.name,amount,description FROM expenses e JOIN categories c ON c.id=e.category_id WHERE e.user_id=? AND transaction_date BETWEEN ? AND ? ORDER BY transaction_date DESC");
    $s->execute([$uid,$start,$end,$uid,$start,$end]); $transactions=$s->fetchAll();
    ?>
    <div class="topbar"><div><p class="eyebrow">ANALYSIS</p><h1>Financial reports</h1><p class="muted">Review your financial activity for a selected period.</p></div></div>
    <section class="panel"><form method="get" class="filter"><input type="hidden" name="page" value="reports"><label>From<input type="date" name="start" value="<?=e($start)?>"></label><label>To<input type="date" name="end" value="<?=e($end)?>"></label><button class="btn">Generate report</button><button type="button" class="btn btn-light" onclick="window.print()">Print / Save PDF</button></form></section>
    <div class="cards three"><div class="stat"><span>Income</span><strong class="positive"><?=money($inc)?></strong></div><div class="stat"><span>Expenses</span><strong class="negative"><?=money($exp)?></strong></div><div class="stat"><span>Net balance</span><strong><?=money($inc-$exp)?></strong></div></div>
    <div class="cards two"><section class="panel"><h2>Expenses by category</h2><?php if(!$byCategory): ?><p class="empty">No expenses in this period.</p><?php else: foreach($byCategory as $c): ?><div class="metric-line"><span><?=e($c['name'])?></span><b><?=money($c['total'])?></b></div><?php endforeach; endif; ?></section><section class="panel"><h2>Transactions</h2><?php if(!$transactions): ?><p class="empty">No transactions in this period.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Date</th><th>Type</th><th>Category</th><th class="right">Amount</th></tr></thead><tbody><?php foreach($transactions as $t): ?><tr><td><?=e($t['transaction_date'])?></td><td><?=e($t['type'])?></td><td><?=e($t['category'])?></td><td class="right"><?=money($t['amount'])?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section></div>
    <?php
} elseif (in_array($page, ['admin','admin-categories','admin-activities','admin-settings','admin-statistics','admin-maintenance'], true)) {
    require_admin();
    $counts = [
      'users'=>(int)db()->query("SELECT COUNT(*) FROM users WHERE role='user'")->fetchColumn(),
      'active'=>(int)db()->query("SELECT COUNT(*) FROM users WHERE role='user' AND is_active=1")->fetchColumn(),
      'income'=>(int)db()->query("SELECT COUNT(*) FROM income")->fetchColumn(),
      'expenses'=>(int)db()->query("SELECT COUNT(*) FROM expenses")->fetchColumn()
    ];
    ?>
    <div class="topbar"><div><p class="eyebrow">SYSTEM ADMINISTRATION</p><h1><?= $page==='admin'?'Administrator dashboard':($page==='admin-categories'?'Category management':($page==='admin-activities'?'System activity':($page==='admin-settings'?'System settings':($page==='admin-maintenance'?'Database maintenance':'System statistics')))) ?></h1><p class="muted">Manage the platform without opening users' private financial records.</p></div></div>
    <div class="admin-links"><a href="index.php?page=admin">Overview</a><a href="index.php?page=admin-categories">Categories</a><a href="index.php?page=admin-activities">Activity logs</a><a href="index.php?page=admin-statistics">Statistics</a><a href="index.php?page=admin-settings">Settings</a><a href="index.php?page=admin-maintenance">Maintenance</a><a href="backup.php">Database backup</a></div>
    <?php if ($page==='admin' || $page==='admin-statistics'): ?>
    <div class="cards four"><div class="stat"><span>Registered users</span><strong><?=$counts['users']?></strong></div><div class="stat"><span>Active users</span><strong><?=$counts['active']?></strong></div><div class="stat"><span>Income records</span><strong><?=$counts['income']?></strong></div><div class="stat"><span>Expense records</span><strong><?=$counts['expenses']?></strong></div></div>
    <?php endif; ?>
    <?php if ($page==='admin' || $page==='admin-statistics'): ?>
    <section class="panel"><h2>Registered user accounts</h2><p class="muted">Account access management only. Private financial values and transactions are not displayed.</p>
    <?php $users=db()->query("SELECT id,name,email,role,is_active,created_at FROM users ORDER BY created_at DESC")->fetchAll(); ?>
    <div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Joined</th><th>Action</th></tr></thead><tbody><?php foreach($users as $u): ?><tr><td><?=e($u['name'])?></td><td><?=e($u['email'])?></td><td><?=e($u['role'])?></td><td><span class="tag <?=$u['is_active']?'green':'orange'?>"><?=$u['is_active']?'Active':'Inactive'?></span></td><td><?=e($u['created_at'])?></td><td><?php if($u['role']==='user'): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="admin_toggle_user"><input type="hidden" name="user_id" value="<?=$u['id']?>"><button class="link"><?= $u['is_active']?'Deactivate':'Activate' ?></button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <?php elseif ($page==='admin-categories'): ?>
    <section class="panel"><h2>Add system category</h2><form method="post" class="filter"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="admin_category_save"><label>Category name<input name="name" maxlength="80" required></label><label>Type<select name="type"><option value="income">Income</option><option value="expense">Expense</option></select></label><button class="btn">Add category</button></form></section>
    <section class="panel"><h2>System categories</h2><?php $cats=db()->query("SELECT * FROM category_templates ORDER BY type,name")->fetchAll(); ?><div class="table-wrap"><table><thead><tr><th>Category</th><th>Type</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($cats as $c): ?><tr><td><?=e($c['name'])?></td><td><?=e(ucfirst($c['type']))?></td><td><?=$c['is_active']?'Active':'Inactive'?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="admin_category_toggle"><input type="hidden" name="category_id" value="<?=$c['id']?>"><button class="link"><?=$c['is_active']?'Deactivate':'Activate'?></button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
    <?php elseif ($page==='admin-activities'): ?>
    <section class="panel"><h2>Recent system activity</h2><?php $logs=db()->query("SELECT l.*,u.name,u.email FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id ORDER BY l.created_at DESC LIMIT 300")->fetchAll(); ?><div class="table-wrap"><table><thead><tr><th>Time</th><th>User</th><th>Event</th><th>Details</th><th>IP address</th></tr></thead><tbody><?php foreach($logs as $l): ?><tr><td><?=e($l['created_at'])?></td><td><?=e($l['name'] ?: 'Deleted/unknown')?></td><td><?=e($l['event'])?></td><td><?=e($l['details'])?></td><td><?=e($l['ip_address'])?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <?php elseif ($page==='admin-maintenance'): ?>
    <section class="panel"><h2>Database maintenance</h2><p class="muted">Optimize database tables to refresh indexes and reclaim some storage where supported. Create a backup before maintenance.</p><form method="post" onsubmit="return confirm('Run database table optimization now?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="admin_db_maintenance"><button class="btn">Optimize database tables</button></form><p><a href="backup.php">Download a database backup</a></p></section>
    <?php elseif ($page==='admin-settings'): ?>
    <?php $site=db()->query("SELECT setting_value FROM system_settings WHERE setting_key='site_name'")->fetchColumn() ?: 'MyFinance'; ?><section class="panel"><h2>General settings</h2><form method="post" class="stack" style="max-width:450px"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="admin_setting_save"><label>System name<input name="site_name" value="<?=e($site)?>" maxlength="100" required></label><button class="btn">Save settings</button></form><p class="muted">Password reset email delivery depends on the server's configured mail service.</p></section>
    <?php endif; ?>
    <?php
} else {
    echo '<section class="panel"><h1>Page not found</h1><a href="index.php">Return to dashboard</a></section>';
}

layout_footer();
