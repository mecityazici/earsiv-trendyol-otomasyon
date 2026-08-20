<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entegrasyon Paneli — GİB e-Arşiv & Trendyol</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ============================================================
           RESET + BASE
           ============================================================ */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            /* Corporate palette — professional indigo/slate */
            --color-bg:        #f1f5f9;
            --color-surface:   #ffffff;
            --color-surface-2: #f8fafc;
            --color-surface-3: #f1f5f9;
            --color-border:    #e2e8f0;
            --color-border-strong: #cbd5e1;
            --color-text:      #0f172a;
            --color-text-soft: #475569;
            --color-text-muted:#94a3b8;

            /* Brand: indigo */
            --brand-50:  #eef2ff;
            --brand-100: #e0e7ff;
            --brand-200: #c7d2fe;
            --brand-500: #6366f1;
            --brand-600: #4f46e5;
            --brand-700: #4338ca;
            --brand-800: #3730a3;

            /* Semantic */
            --success-bg: #ecfdf5;
            --success-fg: #047857;
            --success-bd: #a7f3d0;
            --danger-bg:  #fef2f2;
            --danger-fg:  #b91c1c;
            --danger-bd:  #fecaca;
            --warning-bg: #fffbeb;
            --warning-fg: #b45309;
            --warning-bd: #fde68a;
            --info-bg:    #eff6ff;
            --info-fg:    #1d4ed8;
            --info-bd:    #bfdbfe;

            /* Module accents (nav) */
            --gib-nav-bg:     #eef2ff;
            --gib-nav-border: #c7d2fe;
            --gib-nav-fg:     #3730a3;
            --tr-nav-bg:      #fff7ed;
            --tr-nav-border:  #fed7aa;
            --tr-nav-fg:      #9a3412;
            --automation-nav-bg:     #ecfeff;
            --automation-nav-border: #a5f3fc;
            --automation-nav-fg:     #155e75;

            /* Effects */
            --shadow-sm: 0 1px 2px rgba(15,23,42,0.04), 0 1px 3px rgba(15,23,42,0.06);
            --shadow-md: 0 4px 6px -1px rgba(15,23,42,0.06), 0 2px 4px -2px rgba(15,23,42,0.04);
            --shadow-lg: 0 10px 15px -3px rgba(15,23,42,0.08), 0 4px 6px -4px rgba(15,23,42,0.05);
            --shadow-xl: 0 20px 25px -5px rgba(15,23,42,0.08), 0 8px 10px -6px rgba(15,23,42,0.05);

            --focus-ring: 0 0 0 3px rgba(99, 102, 241, 0.20);

            --radius-sm: 6px;
            --radius:    10px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --radius-xl: 20px;

            --transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1);
        }

        html { -webkit-text-size-adjust: 100%; }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--color-bg);
            background-image:
                radial-gradient(at 0% 0%, rgba(99,102,241,0.06) 0px, transparent 50%),
                radial-gradient(at 100% 100%, rgba(99,102,241,0.04) 0px, transparent 50%);
            min-height: 100vh;
            padding: 24px;
            color: var(--color-text);
            font-size: 14px;
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /* ============================================================
           CONTAINER + LAYOUT
           ============================================================ */
        .container {
            width: 100%;
            max-width: 1400px;
            margin: 0 auto;
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-xl);
            overflow: hidden;
        }

        /* ============================================================
           HEADER
           ============================================================ */
        .header {
            background: linear-gradient(180deg, var(--color-surface) 0%, var(--color-surface-2) 100%);
            padding: 20px 32px;
            border-bottom: 1px solid var(--color-border);
        }
        .header-inner {
            display: flex;
            gap: 20px;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .brand-mark {
            width: 44px;
            height: 44px;
            border-radius: var(--radius);
            background: linear-gradient(135deg, var(--brand-600) 0%, var(--brand-800) 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 18px;
            box-shadow: var(--shadow-md);
            letter-spacing: -0.5px;
        }
        .header h1 {
            font-size: 18px;
            font-weight: 700;
            letter-spacing: -0.3px;
            color: var(--color-text);
            line-height: 1.2;
        }
        .header p {
            margin-top: 2px;
            color: var(--color-text-muted);
            font-size: 12px;
            font-weight: 500;
            letter-spacing: 0.2px;
            text-transform: uppercase;
        }

        .mode-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 11px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            border: 1px solid var(--color-border);
            background: var(--color-surface);
        }
        .mode-badge::before {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: currentColor;
            display: inline-block;
        }
        .mode-badge.mode-prod {
            background: var(--success-bg);
            color: var(--success-fg);
            border-color: var(--success-bd);
        }
        .mode-badge.mode-test {
            background: var(--warning-bg);
            color: var(--warning-fg);
            border-color: var(--warning-bd);
        }

        /* ============================================================
           NAVIGATION
           ============================================================ */
        .nav {
            background: var(--color-surface);
            padding: 14px 24px;
            border-bottom: 1px solid var(--color-border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
            /* AYARLAR açılır menüsünün konum referansı: buton flex-wrap ile nereye
               kayarsa kaysın, menü nav'a göre konumlanıp daima ekran içinde kalır. */
            position: relative;
        }
        .nav-left, .nav-right {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
            align-items: center;
        }
        /* nav-left çok öğeli olduğundan nav-right alt satıra sarabiliyor; margin-left:auto
           onu (AYARLAR grubunu) daima sağda tutar, böylece açılır menü butona yakın kalır. */
        .nav-right {
            margin-left: auto;
        }
        .nav a {
            padding: 8px 14px;
            text-decoration: none;
            color: var(--color-text-soft);
            border-radius: var(--radius);
            transition: var(--transition);
            font-weight: 600;
            font-size: 13px;
            border: 1px solid transparent;
            background: transparent;
            letter-spacing: -0.1px;
            white-space: nowrap;
        }
        .nav a:hover {
            background: var(--color-surface-3);
            color: var(--color-text);
        }
        .nav a.nav-gib {
            background: var(--gib-nav-bg);
            border-color: var(--gib-nav-border);
            color: var(--gib-nav-fg);
        }
        .nav a.nav-trendyol {
            background: var(--tr-nav-bg);
            border-color: var(--tr-nav-border);
            color: var(--tr-nav-fg);
        }
        .nav a.nav-automation {
            background: var(--automation-nav-bg);
            border-color: var(--automation-nav-border);
            color: var(--automation-nav-fg);
        }
        .nav a.active {
            background: var(--brand-600);
            color: #fff !important;
            border-color: var(--brand-600);
            box-shadow: var(--shadow-md);
        }

        /* Settings dropdown (AYARLAR) */
        .nav-dropdown {
            /* static: menü .nav-dropdown'a değil, position:relative olan .nav'a göre
               konumlanır — böylece buton alt satıra kaysa bile menü ekran dışına taşmaz. */
            position: static;
        }
        .nav-dropdown summary {
            list-style: none;
            cursor: pointer;
            user-select: none;
            padding: 8px 14px;
            border-radius: var(--radius);
            color: var(--color-text-soft);
            font-weight: 600;
            font-size: 13px;
            transition: var(--transition);
            border: 1px solid var(--color-border);
            background: var(--color-surface-2);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .nav-dropdown summary::-webkit-details-marker,
        .nav-dropdown summary::marker { display: none; }
        .nav-dropdown summary::after {
            content: '▾';
            font-size: 10px;
            opacity: 0.6;
        }
        .nav-dropdown summary:hover {
            background: var(--color-surface-3);
            border-color: var(--color-border-strong);
        }
        .nav-dropdown summary.active {
            background: var(--brand-600);
            color: #fff;
            border-color: var(--brand-600);
        }
        .nav-dropdown .dropdown-menu {
            display: none;
            position: absolute;
            right: 24px;                     /* nav'ın sağ padding'i hizasında */
            top: calc(100% - 6px);
            min-width: 220px;
            max-width: calc(100vw - 48px);   /* dar ekranda bile viewport'u asla aşma */
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-lg);
            padding: 8px;
            z-index: 1000;
        }
        .nav-dropdown[open] .dropdown-menu { display: block; }
        .nav-dropdown .dropdown-menu a {
            display: block;
            padding: 10px 14px;
            border-radius: var(--radius);
            margin: 2px 0;
            font-size: 13px;
        }

        /* ============================================================
           CONTENT
           ============================================================ */
        .content {
            padding: 32px;
        }
        .content > h2:first-child {
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.4px;
            color: var(--color-text);
            margin-bottom: 20px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--color-border);
        }
        .content > h3 {
            font-size: 16px;
            font-weight: 700;
            color: var(--color-text);
            margin: 24px 0 12px 0;
            letter-spacing: -0.2px;
        }
        .content > p {
            color: var(--color-text-soft);
            margin-bottom: 16px;
        }

        /* ============================================================
           MESSAGES / ALERTS
           ============================================================ */
        .message {
            padding: 14px 18px;
            border-radius: var(--radius-md);
            margin-bottom: 20px;
            font-weight: 500;
            font-size: 14px;
            border: 1px solid;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            line-height: 1.5;
        }
        .message::before {
            font-size: 16px;
            line-height: 1;
            margin-top: 2px;
        }
        .message.success {
            background: var(--success-bg);
            color: var(--success-fg);
            border-color: var(--success-bd);
        }
        .message.success::before { content: '✓'; }
        .message.error {
            background: var(--danger-bg);
            color: var(--danger-fg);
            border-color: var(--danger-bd);
        }
        .message.error::before { content: '⚠'; }
        .message.warning {
            background: var(--warning-bg);
            color: var(--warning-fg);
            border-color: var(--warning-bd);
        }
        .message.warning::before { content: 'i'; }

        /* ============================================================
           FORMS
           ============================================================ */
        .form-group {
            margin-bottom: 18px;
        }
        .form-group label {
            display: block;
            margin-bottom: 6px;
            color: var(--color-text);
            font-weight: 600;
            font-size: 13px;
        }
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 10px 14px;
            border: 1px solid var(--color-border-strong);
            border-radius: var(--radius);
            font-size: 14px;
            font-family: inherit;
            transition: var(--transition);
            background: var(--color-surface);
            color: var(--color-text);
            line-height: 1.5;
        }
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--brand-500);
            box-shadow: var(--focus-ring);
        }
        .form-group input::placeholder,
        .form-group textarea::placeholder {
            color: var(--color-text-muted);
        }
        .form-group small {
            font-size: 12px;
            color: var(--color-text-muted);
            margin-top: 4px;
        }
        .form-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 18px;
        }

        /* ============================================================
           BUTTONS
           ============================================================ */
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 10px 20px;
            border: 1px solid var(--color-border-strong);
            border-radius: var(--radius);
            font-size: 14px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            background: var(--color-surface);
            color: var(--color-text);
            line-height: 1.4;
            white-space: nowrap;
        }
        .btn:hover {
            background: var(--color-surface-3);
            border-color: var(--color-border-strong);
            transform: translateY(-1px);
            box-shadow: var(--shadow-sm);
        }
        .btn:active {
            transform: translateY(0);
        }
        .btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }
        .btn-primary {
            background: linear-gradient(180deg, var(--brand-600) 0%, var(--brand-700) 100%);
            color: #fff;
            border-color: var(--brand-700);
            box-shadow: 0 1px 2px rgba(67, 56, 202, 0.2);
        }
        .btn-primary:hover {
            background: linear-gradient(180deg, var(--brand-700) 0%, var(--brand-800) 100%);
            border-color: var(--brand-800);
            color: #fff;
            box-shadow: 0 4px 12px rgba(67, 56, 202, 0.3);
        }
        .btn-secondary {
            background: var(--color-text-soft);
            color: #fff;
            border-color: var(--color-text-soft);
        }
        .btn-secondary:hover {
            background: var(--color-text);
            border-color: var(--color-text);
            color: #fff;
        }

        /* Item sections */
        .items-section {
            background: var(--color-surface-2);
            padding: 20px;
            border-radius: var(--radius-md);
            margin-top: 20px;
            border: 1px solid var(--color-border);
        }
        .item-row {
            background: var(--color-surface);
            padding: 16px;
            border-radius: var(--radius);
            margin-bottom: 12px;
            border: 1px solid var(--color-border);
        }
        .item-row h4 {
            margin-bottom: 12px;
            color: var(--brand-700);
            font-size: 14px;
            font-weight: 700;
        }
        .btn-remove {
            background: var(--danger-fg);
            color: #fff;
            padding: 6px 12px;
            border: 1px solid var(--danger-fg);
            border-radius: var(--radius-sm);
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
        }
        .btn-remove:hover {
            background: #991b1b;
            border-color: #991b1b;
        }
        .btn-add {
            background: var(--success-fg);
            color: #fff;
            padding: 8px 16px;
            border: 1px solid var(--success-fg);
            border-radius: var(--radius);
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            margin-top: 10px;
        }
        .btn-add:hover {
            background: #065f46;
            border-color: #065f46;
        }

        /* ============================================================
           TABLES
           ============================================================ */
        table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            margin-top: 16px;
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            overflow: hidden;
            font-size: 13px;
        }
        table th,
        table td {
            padding: 10px 14px;
            text-align: left;
            border-bottom: 1px solid var(--color-border);
            vertical-align: top;
        }
        table thead th {
            background: var(--color-surface-2);
            font-weight: 700;
            color: var(--color-text);
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border-bottom: 1px solid var(--color-border-strong);
        }
        table tbody tr:last-child td {
            border-bottom: none;
        }
        table tbody tr:hover {
            background: var(--color-surface-2);
        }

        /* ============================================================
           BADGES
           ============================================================ */
        .badge {
            display: inline-flex;
            align-items: center;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.2px;
            border: 1px solid transparent;
        }
        .badge-success {
            background: var(--success-bg);
            color: var(--success-fg);
            border-color: var(--success-bd);
        }
        .badge-warning {
            background: var(--warning-bg);
            color: var(--warning-fg);
            border-color: var(--warning-bd);
        }

        .order-row { background: var(--color-surface-2); }
        .product-row td { font-size: 12px; color: var(--color-text-soft); }
        .product-row td:first-child { padding-left: 32px; }
        .table-wrap { width: 100%; overflow-x: auto; }

        /* ============================================================
           FILTER SECTION
           ============================================================ */
        .filter-section {
            background: var(--color-surface-2);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            padding: 18px;
            margin-bottom: 20px;
        }
        .filter-section h4 {
            margin: 0 0 14px 0;
            color: var(--color-text);
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.6px;
            text-transform: uppercase;
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 14px;
        }
        .filter-group {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .filter-group label {
            font-size: 11px;
            font-weight: 700;
            color: var(--color-text-muted);
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }
        .filter-group input,
        .filter-group select {
            padding: 8px 12px;
            border: 1px solid var(--color-border-strong);
            border-radius: var(--radius);
            font-size: 13px;
            font-family: inherit;
            background: var(--color-surface);
            color: var(--color-text);
            transition: var(--transition);
        }
        .filter-group input:focus,
        .filter-group select:focus {
            outline: none;
            border-color: var(--brand-500);
            box-shadow: var(--focus-ring);
        }

        /* ============================================================
           USER + LOGOUT (right of nav)
           ============================================================ */
        .user-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 12px;
            background: var(--color-surface-2);
            border: 1px solid var(--color-border);
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            color: var(--color-text-soft);
            margin-right: 8px;
        }
        .logout-btn {
            padding: 8px 16px !important;
            background: var(--danger-bg) !important;
            color: var(--danger-fg) !important;
            border: 1px solid var(--danger-bd) !important;
            border-radius: var(--radius) !important;
            text-decoration: none !important;
            font-size: 12px !important;
            font-weight: 700 !important;
            transition: var(--transition) !important;
        }
        .logout-btn:hover {
            background: var(--danger-fg) !important;
            color: #fff !important;
            border-color: var(--danger-fg) !important;
        }

        /* ============================================================
           RESPONSIVE
           ============================================================ */
        @media (max-width: 768px) {
            body { padding: 12px; }
            .content { padding: 20px; }
            .header { padding: 16px 20px; }
            .nav { padding: 10px 16px; }
            .header h1 { font-size: 16px; }
        }

        /* ============================================================
           UTILITIES
           ============================================================ */
        code {
            font-family: 'SF Mono', Monaco, Consolas, monospace;
            font-size: 12px;
            background: var(--color-surface-3);
            padding: 2px 6px;
            border-radius: 4px;
            color: var(--brand-700);
            font-weight: 500;
        }
        hr {
            border: none;
            border-top: 1px solid var(--color-border);
            margin: 24px 0;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <?php $modeLabel = strtoupper((string) ($config['mode'] ?? 'test')); ?>
            <?php $modeClass = strtolower((string) ($config['mode'] ?? 'test')) === 'prod' ? 'mode-prod' : 'mode-test'; ?>
            <div class="header-inner">
                <div class="brand">
                    <div class="brand-mark">EP</div>
                    <div>
                        <h1>Entegrasyon Paneli</h1>
                        <p>GİB e-Arşiv · Trendyol</p>
                    </div>
                </div>
                <div>
                    <span class="mode-badge <?= htmlspecialchars($modeClass) ?>">Mod: <?= htmlspecialchars($modeLabel) ?></span>
                </div>
            </div>
        </div>
