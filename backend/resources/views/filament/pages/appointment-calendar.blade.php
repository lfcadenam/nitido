<x-filament-panels::page>
    @php
        $data = $this->getCalendarData();
        $selectedApt = $this->selectedAppointment;
        $services = $this->services;
    @endphp

    <style>
        .salonesgo-container {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            color: #1e293b;
            width: 100%;
        }

        /* 2-Column SaaS Layout */
        .salonesgo-grid-layout {
            display: grid;
            grid-template-columns: 260px minmax(0, 1fr);
            gap: 24px;
            background: #ffffff;
            border-radius: 24px;
            border: 1px solid #E2E8F0;
            box-shadow: 0 4px 20px -2px rgba(13, 148, 136, 0.04);
            padding: 24px;
            min-width: 0;
        }

        @media (max-width: 1100px) {
            .salonesgo-grid-layout {
                grid-template-columns: minmax(0, 1fr);
                gap: 20px;
            }
        }

        @media (max-width: 640px) {
            .salonesgo-grid-layout {
                padding: 14px;
                border-radius: 14px;
                gap: 16px;
            }
        }

        /* LEFT SIDEBAR PALETTE */
        .salonesgo-left-panel {
            display: flex;
            flex-direction: column;
            gap: 18px;
            border-right: 1px solid #E2E8F0;
            padding-right: 24px;
            min-width: 0;
        }
        @media (max-width: 1100px) {
            .salonesgo-left-panel {
                border-right: none;
                border-bottom: 1px solid #E2E8F0;
                padding-right: 0;
                padding-bottom: 20px;
            }
        }

        .btn-nueva-reserva {
            background-color: #0d9488;
            color: #ffffff;
            font-weight: 700;
            font-size: 13px;
            padding: 12px 18px;
            border-radius: 12px;
            border: none;
            width: 100%;
            text-align: center;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(13, 148, 136, 0.25);
            transition: all 0.15s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .btn-nueva-reserva:hover {
            background-color: #0f766e;
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(13, 148, 136, 0.35);
        }

        .palette-instruction {
            font-size: 12px;
            color: #64748b;
            line-height: 1.4;
            font-weight: 500;
        }

        /* Filter Card Styles */
        .filter-card {
            background: #f8fafc;
            border: 1px solid #E2E8F0;
            border-radius: 14px;
            padding: 14px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .filter-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .filter-card-title {
            font-size: 11px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .filter-card-badge {
            font-size: 10px;
            font-weight: 700;
            background: #E2E8F0;
            color: #0f766e;
            padding: 2px 6px;
            border-radius: 6px;
        }

        .filter-pills-container {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .filter-pill-btn {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 10px;
            border-radius: 10px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            font-size: 12px;
            font-weight: 600;
            color: #334155;
            cursor: pointer;
            transition: all 0.15s ease;
            text-align: left;
            width: 100%;
        }

        .filter-pill-btn:hover {
            background: #f0fdf9;
            border-color: #a7f3d0;
            color: #0d9488;
        }

        .filter-pill-btn.active-filter {
            background: #e6f7f2;
            border-color: #99f6e4;
            color: #0d9488;
            font-weight: 700;
            box-shadow: 0 1px 3px rgba(13, 148, 136, 0.1);
        }

        .filter-count-badge {
            font-size: 11px;
            font-weight: 700;
            background: #f1f5f9;
            color: #475569;
            padding: 1px 7px;
            border-radius: 6px;
        }

        .active-filter .filter-count-badge {
            background: #ffffff;
            color: #0d9488;
        }

        .count-emerald { color: #059669; }
        .count-amber { color: #d97706; }

        /* Select Input */
        .filter-select-wrapper {
            position: relative;
        }

        .filter-select-input {
            width: 100%;
            font-size: 12px;
            font-weight: 600;
            color: #1e293b;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 8px 10px;
            cursor: pointer;
            outline: none;
            transition: border-color 0.15s ease;
        }

        .filter-select-input:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 2px rgba(13, 148, 136, 0.15);
        }

        .reset-filter-btn {
            font-size: 11px;
            font-weight: 600;
            color: #0d9488;
            background: transparent;
            border: none;
            cursor: pointer;
            text-align: left;
            padding: 2px 0;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .reset-filter-btn:hover {
            text-decoration: underline;
        }

        /* Summary Card */
        .agenda-mini-stats {
            display: flex;
            flex-direction: column;
            gap: 6px;
            font-size: 12px;
        }

        .mini-stat-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 4px 0;
            border-bottom: 1px dashed #e2e8f0;
        }
        .mini-stat-row:last-child {
            border-bottom: none;
        }

        .stat-label {
            color: #64748b;
            font-weight: 500;
        }

        .stat-value {
            font-weight: 700;
            color: #1e293b;
        }

        /* RIGHT CALENDAR VIEW */
        .salonesgo-calendar-panel {
            display: flex;
            flex-direction: column;
            gap: 16px;
            min-width: 0;
        }

        .cal-header-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding-bottom: 16px;
            border-bottom: 1px solid #f1f5f9;
        }

        @media (max-width: 640px) {
            .cal-header-bar {
                flex-direction: column;
                align-items: stretch;
                gap: 12px;
            }
            .cal-header-bar > * {
                display: flex;
                justify-content: center;
            }
            .cal-month-title {
                text-align: center;
                font-size: 16px !important;
            }
            .cal-nav-group, .cal-view-group {
                width: 100%;
                justify-content: space-between;
            }
            .cal-view-btn, .cal-nav-btn {
                flex: 1;
                text-align: center;
            }
        }

        .cal-nav-group {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 4px;
        }
        .cal-nav-btn {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            padding: 7px 11px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            color: #334155;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .cal-nav-btn:hover {
            background: #f1f5f9;
            color: #0f172a;
            border-color: #cbd5e1;
            transform: translateY(-1px);
        }
        .cal-today-pill {
            background: #0d9488;
            color: #ffffff;
            border: none;
            padding: 6px 14px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            transition: all 0.15s ease;
            box-shadow: 0 1px 3px rgba(13, 148, 136, 0.3);
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .cal-today-pill:hover {
            background: #0f766e;
            transform: translateY(-1px);
        }

        .cal-date-picker-input {
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            font-size: 12px;
            font-weight: 700;
            padding: 6px 12px;
            border-radius: 10px;
            outline: none;
            cursor: pointer;
            transition: all 0.15s ease;
            font-family: inherit;
        }
        .cal-date-picker-input:hover, .cal-date-picker-input:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 2px rgba(13, 148, 136, 0.15);
        }

        .cal-month-title {
            font-size: 20px;
            font-weight: 900;
            color: #0f172a;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .cal-view-group {
            display: inline-flex;
            background: #f1f5f9;
            border-radius: 12px;
            padding: 4px;
            border: 1px solid #e2e8f0;
            gap: 4px;
        }
        .cal-view-btn {
            background: transparent;
            border: none;
            padding: 6px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            color: #64748b;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .cal-view-btn.active {
            background: #ffffff;
            color: #0d9488;
            font-weight: 800;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
        }

        /* MONTH VIEW WRAPPER & TABLE */
        .month-scroll-wrapper {
            width: 100%;
            overflow-x: auto;
            padding-bottom: 6px;
            -webkit-overflow-scrolling: touch;
        }

        .salonesgo-month-table {
            width: 100%;
            min-width: 650px;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .salonesgo-month-table th {
            padding: 10px 6px;
            text-align: center;
            font-size: 11px;
            font-weight: 800;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid #e2e8f0;
            background: #f8fafc;
        }
        .salonesgo-month-table td {
            height: 115px;
            vertical-align: top;
            padding: 8px;
            border: 1px solid #e2e8f0;
            position: relative;
            background: #ffffff;
            transition: all 0.15s ease;
        }
        .salonesgo-month-table td.month-day-cell {
            cursor: pointer;
        }
        .salonesgo-month-table td.month-day-cell:hover {
            background: #f0fdf9;
            border-color: #99f6e4;
            box-shadow: inset 0 0 0 1px #0d9488;
        }
        .salonesgo-month-table td.out-month {
            background: #f8fafc;
            color: #cbd5e1;
        }
        .salonesgo-month-table td.today-cell {
            background: #f0fdf9;
            border: 2px solid #0d9488;
        }

        .day-header-num {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 6px;
        }
        .day-num-text {
            font-size: 13px;
            font-weight: 800;
            color: #334155;
            padding: 2px 6px;
            border-radius: 6px;
            transition: all 0.15s ease;
        }
        .day-count-badge {
            font-size: 10px;
            font-weight: 800;
            background: #e6f7f2;
            color: #0d9488;
            padding: 2px 7px;
            border-radius: 9999px;
            border: 1px solid #a7f3d0;
            display: inline-flex;
            align-items: center;
            line-height: 1;
        }
        .day-num-text:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .today-cell .day-num-text {
            color: #0d9488;
            background: #ccfbf1;
            padding: 2px 6px;
            border-radius: 6px;
        }
        .today-cell .day-num-text:hover {
            background: #99f6e4;
        }

        /* Event Pill inside Cell */
        .salonesgo-event-pill {
            padding: 4px 8px;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            margin-bottom: 4px;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            gap: 4px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        .salonesgo-event-pill:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 6px rgba(0,0,0,0.12);
        }
        .pill-purple { background: #8b5cf6; color: #ffffff; }
        .pill-blue { background: #0284c7; color: #ffffff; }
        .pill-rose { background: #e11d48; color: #ffffff; }
        .pill-amber { background: #d97706; color: #ffffff; }
        .pill-emerald { background: #0d9488; color: #ffffff; }

        /* ============================================================
           GOOGLE CALENDAR TIME GRID SYSTEM (DAY & WEEK VIEWS)
           ============================================================ */
        .gcal-wrapper {
            background: #ffffff;
            border: 1px solid #E2E8F0;
            border-radius: 18px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 4px 16px -2px rgba(0, 0, 0, 0.04);
            width: 100%;
        }

        .gcal-header-row {
            display: flex;
            background: #ffffff;
            border-bottom: 1px solid #E2E8F0;
            position: sticky;
            top: 0;
            z-index: 25;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.02);
        }

        .gcal-corner-cell {
            width: 72px;
            min-width: 72px;
            max-width: 72px;
            padding: 10px 10px 6px 0;
            text-align: right;
            border-right: 1px solid #E2E8F0;
            display: flex;
            align-items: flex-end;
            justify-content: flex-end;
            box-sizing: border-box;
            background: #fafafa;
        }

        .gcal-timezone-label {
            font-size: 10px;
            font-weight: 700;
            color: #64748b;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            line-height: 1;
            margin-bottom: 2px;
        }

        .gcal-days-header-container {
            display: flex;
            flex: 1;
            min-width: 0;
            background: #ffffff;
        }

        .gcal-day-header-cell {
            flex: 1;
            min-width: 0;
            padding: 8px 6px 6px 6px;
            text-align: center;
            border-right: 1px solid #E2E8F0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 2px;
            box-sizing: border-box;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .gcal-day-header-cell:hover {
            background-color: #f8fafc;
        }

        .gcal-day-header-cell:hover .gcal-day-badge:not(.is-today *) {
            background-color: #e2e8f0;
            color: #0f172a;
        }

        .gcal-day-header-cell:last-child {
            border-right: none;
        }

        .gcal-day-abbr {
            font-size: 11px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .gcal-day-badge {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            font-weight: 600;
            color: #1e293b;
            line-height: 1;
            transition: all 0.15s ease;
        }

        .gcal-day-header-cell.is-today .gcal-day-abbr {
            color: #0d9488;
        }

        .gcal-day-header-cell.is-today .gcal-day-badge {
            background: #0d9488;
            color: #ffffff;
            font-weight: 700;
            font-size: 16px;
            box-shadow: 0 1px 4px rgba(13, 148, 136, 0.25);
        }

        /* Time Grid Body */
        .gcal-scroll-body {
            display: flex;
            overflow-y: auto;
            max-height: 720px;
            position: relative;
            background: #ffffff;
        }

        .gcal-time-axis-col {
            width: 72px;
            min-width: 72px;
            max-width: 72px;
            border-right: 1px solid #E2E8F0;
            background: #ffffff;
            user-select: none;
            box-sizing: border-box;
        }

        .gcal-time-axis-slot {
            height: 64px;
            text-align: right;
            padding-right: 10px;
            font-size: 11px;
            font-weight: 600;
            color: #64748b;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            box-sizing: border-box;
            border-bottom: 1px solid #E2E8F0;
        }

        .gcal-grid-columns {
            display: flex;
            flex: 1;
            min-width: 0;
            position: relative;
        }

        .gcal-day-column {
            flex: 1;
            min-width: 0;
            border-right: 1px solid #E2E8F0;
            position: relative;
            height: 896px; /* 14 slots (7:00 a 20:00) * 64px */
            box-sizing: border-box;
        }

        .gcal-day-column:last-child {
            border-right: none;
        }

        .gcal-grid-lines {
            position: absolute;
            inset: 0;
            pointer-events: auto;
        }

        .gcal-hour-grid-row {
            height: 64px;
            border-bottom: 1px solid #E2E8F0;
            box-sizing: border-box;
            position: relative;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .gcal-hour-grid-row:hover {
            background-color: rgba(0, 201, 117, 0.08);
        }

        .gcal-half-hour-line {
            position: absolute;
            top: 32px;
            left: 0;
            right: 0;
            border-top: 1px dashed #f1f5f9;
        }

        /* Red Now Indicator (Google Calendar Signature) */
        .gcal-now-line {
            position: absolute;
            left: 0;
            right: 0;
            height: 2px;
            background: #ea4335;
            z-index: 22;
            pointer-events: none;
        }

        .gcal-now-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: #ea4335;
            position: absolute;
            left: -5px;
            top: -4px;
        }

        /* Blocked Slots */
        .gcal-blocked-slot {
            position: absolute;
            left: 4px;
            right: 4px;
            border-radius: 6px;
            background: #f1f5f9;
            border-left: 3px solid #94a3b8;
            color: #64748b;
            font-size: 11px;
            font-weight: 600;
            padding: 4px 8px;
            overflow: hidden;
            z-index: 8;
            box-sizing: border-box;
        }

        /* Event Cards (Google Calendar Distinctive Service Cards) */
        .gcal-event-card {
            position: absolute;
            border-radius: 8px;
            padding: 6px 10px;
            cursor: pointer;
            overflow: hidden;
            z-index: 15;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            gap: 2px;
            box-sizing: border-box;
            border: 1.5px solid transparent;
            border-left: 5px solid transparent !important;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.05);
            transition: all 0.15s ease;
        }

        .gcal-event-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.14);
            z-index: 30;
        }

        .gcal-event-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            min-width: 0;
            line-height: 1.25;
        }

        .gcal-event-title {
            font-size: 12px;
            font-weight: 800;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            flex: 1;
        }

        .gcal-service-badge {
            font-size: 9px;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: 9999px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            flex-shrink: 0;
            line-height: 1.3;
        }

        .gcal-event-subtitle {
            font-size: 11px;
            font-weight: 600;
            line-height: 1.25;
            display: flex;
            align-items: center;
            gap: 4px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .gcal-time-pill {
            font-weight: 700;
        }

        .gcal-client-name {
            font-weight: 600;
            opacity: 0.9;
        }

        [x-cloak] { display: none !important; }

        /* CIERRA-STYLE MODALS */
        .cal-modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.45);
            backdrop-filter: blur(6px);
            z-index: 40;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }

        .cal-modal-container {
            background: #ffffff;
            border-radius: 22px;
            max-width: 540px;
            width: 100%;
            overflow: hidden;
            box-shadow: 0 20px 40px -15px rgba(0, 0, 0, 0.15), 0 0 0 1px rgba(226, 240, 234, 0.8);
            border: 1px solid #E2E8F0;
            animation: cierraModalPop 0.2s cubic-bezier(0.16, 1, 0.3, 1);
            display: flex;
            flex-direction: column;
        }

        @keyframes cierraModalPop {
            from { opacity: 0; transform: scale(0.96) translateY(6px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }

        /* Modal Header (Cierra Style) */
        .cierra-modal-header {
            padding: 18px 22px;
            background: #f0fdf9;
            border-bottom: 1px solid #E2E8F0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: relative;
        }

        .cierra-modal-header.purple-theme {
            background: #faf5ff;
            border-bottom-color: #f3e8ff;
        }

        .cierra-header-left {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .cierra-icon-box {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: #0d9488;
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            box-shadow: 0 4px 10px rgba(13, 148, 136, 0.25);
            flex-shrink: 0;
        }

        .cierra-icon-box.purple {
            background: #7e22ce;
            box-shadow: 0 4px 10px rgba(126, 34, 206, 0.25);
        }

        .cierra-header-info {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .cierra-header-title-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .cierra-header-title {
            font-size: 15px;
            font-weight: 800;
            color: #0f172a;
            margin: 0;
            line-height: 1.2;
        }

        .cierra-status-pill {
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 9999px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .cierra-status-pill.confirmed, .cierra-status-pill.CONFIRMED {
            background: #e6f7f2;
            color: #0d9488;
            border: 1px solid #a7f3d0;
        }
        .cierra-status-pill.pending_verification, .cierra-status-pill.PENDING_VERIFICATION {
            background: #fffbeb;
            color: #d97706;
            border: 1px solid #fde68a;
        }
        .cierra-status-pill.completed, .cierra-status-pill.COMPLETED {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #bfdbfe;
        }
        .cierra-status-pill.cancelled, .cierra-status-pill.CANCELLED {
            background: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .cierra-header-sub {
            font-size: 11px;
            font-weight: 600;
            color: #64748b;
        }

        .cierra-modal-close {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            color: #64748b;
            width: 32px;
            height: 32px;
            border-radius: 50%;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 700;
            transition: all 0.15s ease;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .cierra-modal-close:hover {
            background: #f1f5f9;
            color: #0f172a;
            border-color: #cbd5e1;
        }

        /* Modal Body */
        .cierra-modal-body {
            padding: 18px 22px;
            display: flex;
            flex-direction: column;
            gap: 12px;
            max-height: 72vh;
            overflow-y: auto;
        }

        /* Cierra Sub-Card Box */
        .cierra-section-box {
            background: #f8fafc;
            border: 1px solid #E2E8F0;
            border-radius: 14px;
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .cierra-section-header {
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #64748b;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        /* 3-Column Financial Grid */
        .cierra-finance-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }
        @media (max-width: 480px) {
            .cierra-finance-grid {
                grid-template-columns: 1fr;
            }
        }

        .cierra-finance-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 8px 10px;
            text-align: center;
        }
        .cierra-finance-box.highlight {
            background: #f0fdf9;
            border-color: #a7f3d0;
        }
        .cierra-finance-label {
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
        }
        .cierra-finance-val {
            font-size: 13px;
            font-weight: 800;
            color: #0f172a;
            margin-top: 2px;
        }
        .cierra-finance-val.green {
            color: #0d9488;
        }

        /* Modal Footer */
        .cierra-modal-footer {
            padding: 14px 22px;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
        }

        /* Nuvex Modern Curve UI — Dark Mode Support */
        .dark .salonesgo-grid-layout {
            background: #1E293B !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
            color: #F8FAFC !important;
            box-shadow: 0 4px 25px -2px rgba(0, 0, 0, 0.3) !important;
        }
        .dark .salonesgo-left-panel {
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .filter-card {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .filter-card-title,
        .dark .stat-label {
            color: #94A3B8 !important;
        }
        .dark .stat-value {
            color: #F8FAFC !important;
        }
        .dark .service-filter-item {
            color: #CBD5E1 !important;
        }
        .dark .service-filter-item:hover {
            background: #141D2B !important;
        }
        .dark .cal-month-title {
            color: #F8FAFC !important;
        }
        .dark .cal-nav-btn {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.1) !important;
            color: #CBD5E1 !important;
        }
        .dark .cal-view-btn {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.1) !important;
            color: #94A3B8 !important;
        }
        .dark .cal-view-btn.active {
            background: #0d9488 !important;
            color: #FFFFFF !important;
        }
        .dark .salonesgo-month-table th {
            background: #182234 !important;
            color: #94A3B8 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .salonesgo-month-table td {
            background: #1E293B !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .salonesgo-month-table td.out-month {
            background: #141D2B !important;
        }
        .dark .salonesgo-month-table td.today-cell {
            background: rgba(13, 148, 136, 0.08) !important;
            border-color: #0d9488 !important;
        }
        .dark .day-num-text {
            color: #CBD5E1 !important;
        }
        .dark .week-day-column {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .week-day-header {
            background: #141D2B !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .week-day-name {
            color: #94A3B8 !important;
        }
        .dark .week-day-num {
            color: #F8FAFC !important;
        }
        .dark .cal-modal-container {
            background: #1E293B !important;
            border-color: rgba(255, 255, 255, 0.1) !important;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6) !important;
        }
        .dark .cierra-modal-header {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .cierra-header-title {
            color: #FFFFFF !important;
        }
        .dark .cierra-header-sub {
            color: #94A3B8 !important;
        }
        .dark .cierra-modal-close {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.1) !important;
            color: #CBD5E1 !important;
        }
        .dark .cierra-modal-body {
            background: #1E293B !important;
        }
        .dark .cierra-section-box {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .cierra-finance-box {
            background: #141D2B !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }
        .dark .cierra-finance-val {
            color: #FFFFFF !important;
        }
        .dark .cierra-modal-footer {
            background: #182234 !important;
            border-color: rgba(255, 255, 255, 0.08) !important;
        }

        /* ==========================================================================
           VETSYSTEMSAAS / NUVEX MODERN CURVE UI - HYBRID DASHBOARD STYLES
           ========================================================================== */
        .vet-header-wrap {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 20px;
        }
        .vet-title {
            font-size: 28px;
            font-weight: 800;
            color: #00875a;
            letter-spacing: -0.025em;
            line-height: 1.15;
            margin: 0;
        }
        .dark .vet-title {
            color: #10b981;
        }
        .vet-subtitle {
            font-size: 13.5px;
            color: #64748b;
            margin-top: 4px;
            margin-bottom: 0;
        }
        .dark .vet-subtitle {
            color: #94a3b8;
        }
        .vet-header-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .vet-pill-segmented {
            display: inline-flex;
            background: #f1f5f9;
            padding: 3px;
            border-radius: 9999px;
            border: 1px solid #e2e8f0;
        }
        .dark .vet-pill-segmented {
            background: #1e293b;
            border-color: rgba(255, 255, 255, 0.08);
        }
        .vet-pill-btn {
            padding: 7px 16px;
            border-radius: 9999px;
            font-size: 13px;
            font-weight: 600;
            color: #64748b;
            text-decoration: none;
            background: transparent;
            border: none;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .dark .vet-pill-btn {
            color: #94a3b8;
        }
        .vet-pill-btn.active, .vet-pill-btn:hover {
            color: #0f172a;
        }
        .dark .vet-pill-btn.active, .dark .vet-pill-btn:hover {
            color: #ffffff;
        }
        .vet-pill-btn.active {
            background: #ffffff;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
        }
        .dark .vet-pill-btn.active {
            background: #0f172a;
        }
        .vet-filter-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 16px;
            border-radius: 9999px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            font-size: 13px;
            font-weight: 600;
            color: #475569;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .dark .vet-filter-btn {
            background: #1e293b;
            border-color: rgba(255, 255, 255, 0.1);
            color: #cbd5e1;
        }
        .vet-filter-btn:hover, .vet-filter-btn.active {
            border-color: #00875a;
            color: #00875a;
        }
        .dark .vet-filter-btn:hover, .dark .vet-filter-btn.active {
            border-color: #10b981;
            color: #10b981;
        }
        .vet-btn-primary {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 20px;
            border-radius: 9999px;
            background: #00875a;
            color: #ffffff;
            font-size: 13.5px;
            font-weight: 700;
            border: none;
            cursor: pointer;
            box-shadow: 0 4px 14px rgba(0, 135, 90, 0.25);
            transition: all 0.15s ease;
        }
        .vet-btn-primary:hover {
            background: #00734c;
            transform: translateY(-1px);
            box-shadow: 0 6px 18px rgba(0, 135, 90, 0.35);
        }
        .vet-filters-bar {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            padding: 16px 20px;
            margin-bottom: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 16px;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.02);
        }
        .dark .vet-filters-bar {
            background: #1e293b;
            border-color: rgba(255, 255, 255, 0.08);
        }
        .vet-middle-grid {
            display: grid;
            grid-template-columns: 290px minmax(0, 1fr);
            gap: 22px;
            margin-bottom: 22px;
        }
        @media (max-width: 1024px) {
            .vet-middle-grid {
                grid-template-columns: 1fr;
            }
        }
        .vet-left-col {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }
        .vet-card {
            background: #ffffff;
            border-radius: 22px;
            border: 1px solid #edf2f7;
            box-shadow: 0 4px 16px -2px rgba(0, 0, 0, 0.03);
            overflow: hidden;
        }
        .dark .vet-card {
            background: #1e293b;
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-card-hoy {
            padding: 20px 22px;
        }
        .vet-card-header-label {
            font-size: 11px;
            font-weight: 800;
            color: #94a3b8;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-bottom: 16px;
        }
        .vet-stat-list {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .vet-stat-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .vet-stat-name {
            font-size: 13.5px;
            font-weight: 600;
            color: #334155;
        }
        .dark .vet-stat-name {
            color: #cbd5e1;
        }
        .vet-stat-badge {
            font-size: 12px;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 8px;
            min-width: 32px;
            text-align: center;
        }
        .badge-emerald {
            background: #d1fae5;
            color: #065f46;
        }
        .dark .badge-emerald {
            background: rgba(16, 185, 129, 0.15);
            color: #6ee7b7;
        }
        .badge-amber {
            background: #fef3c7;
            color: #92400e;
        }
        .dark .badge-amber {
            background: rgba(245, 158, 11, 0.15);
            color: #fde68a;
        }
        .badge-rose {
            background: #fee2e2;
            color: #991b1b;
        }
        .dark .badge-rose {
            background: rgba(239, 68, 68, 0.15);
            color: #fca5a5;
        }
        .vet-card-spotlight {
            background: #00875a;
            border-radius: 22px;
            padding: 24px;
            position: relative;
            overflow: hidden;
            color: #ffffff;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 190px;
            box-shadow: 0 8px 24px -4px rgba(0, 135, 90, 0.28);
        }
        .vet-spotlight-watermark {
            position: absolute;
            right: -12px;
            bottom: -16px;
            width: 120px;
            height: 120px;
            opacity: 0.12;
            pointer-events: none;
            color: #ffffff;
        }
        .vet-spotlight-content {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            height: 100%;
            justify-content: space-between;
            gap: 14px;
        }
        .vet-spotlight-title {
            font-size: 17px;
            font-weight: 700;
            color: #ffffff;
            margin: 0;
        }
        .vet-spotlight-body {
            font-size: 13px;
            color: rgba(255, 255, 255, 0.92);
            line-height: 1.45;
            margin: 0;
        }
        .vet-spotlight-btn {
            background: rgba(255, 255, 255, 0.2);
            backdrop-filter: blur(4px);
            border: 1px solid rgba(255, 255, 255, 0.35);
            color: #ffffff;
            border-radius: 9999px;
            padding: 8px 18px;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            transition: all 0.15s ease;
            width: fit-content;
        }
        .vet-spotlight-btn:hover {
            background: #ffffff;
            color: #00875a;
        }
        .vet-table-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .vet-table-header-title {
            padding: 18px 22px 14px 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #f1f5f9;
        }
        .dark .vet-table-header-title {
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-table-title-text {
            font-size: 15px;
            font-weight: 700;
            color: #1e293b;
        }
        .dark .vet-table-title-text {
            color: #f8fafc;
        }
        .vet-table-header-sub {
            font-size: 12px;
            font-weight: 500;
            color: #94a3b8;
        }
        .vet-table-responsive {
            overflow-x: auto;
            flex: 1;
        }
        .vet-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }
        .vet-table th {
            padding: 12px 16px;
            font-size: 11px;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            border-bottom: 1px solid #f1f5f9;
            background: #fafbfc;
        }
        .dark .vet-table th {
            background: #182234;
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-table td {
            padding: 13px 16px;
            border-bottom: 1px solid #f8fafc;
            vertical-align: middle;
        }
        .dark .vet-table td {
            border-color: rgba(255, 255, 255, 0.04);
        }
        .vet-table-row {
            cursor: pointer;
            transition: background 0.12s ease;
        }
        .vet-table-row:hover {
            background: #f8fafc;
        }
        .dark .vet-table-row:hover {
            background: #182234;
        }
        .vet-pill-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 11px;
            border-radius: 9999px;
            font-size: 11.5px;
            font-weight: 600;
        }
        .pill-status-confirmed {
            background: #e6f7f0;
            color: #00875a;
        }
        .dark .pill-status-confirmed {
            background: rgba(0, 135, 90, 0.15);
            color: #6ee7b7;
        }
        .pill-status-pending {
            background: #fef9ec;
            color: #d97706;
        }
        .dark .pill-status-pending {
            background: rgba(217, 119, 6, 0.15);
            color: #fde68a;
        }
        .pill-status-cancelled {
            background: #fef2f2;
            color: #dc2626;
        }
        .dark .pill-status-cancelled {
            background: rgba(220, 38, 38, 0.15);
            color: #fca5a5;
        }
        .pill-status-completed {
            background: #eff6ff;
            color: #2563eb;
        }
        .dark .pill-status-completed {
            background: rgba(37, 99, 235, 0.15);
            color: #93c5fd;
        }
        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
        }
        .dot-confirmed { background: #00875a; }
        .dot-pending { background: #d97706; }
        .dot-cancelled { background: #dc2626; }
        .dot-completed { background: #2563eb; }
        .vet-table-footer {
            padding: 13px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-top: 1px solid #f1f5f9;
            background: #ffffff;
        }
        .dark .vet-table-footer {
            background: #1e293b;
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-footer-text {
            font-size: 12px;
            color: #94a3b8;
            font-weight: 500;
        }
        .vet-pagination-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .vet-page-nav-btn {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #64748b;
            cursor: pointer;
            transition: 0.15s ease;
        }
        .dark .vet-page-nav-btn {
            background: #182234;
            border-color: rgba(255, 255, 255, 0.1);
            color: #94a3b8;
        }
        .vet-page-nav-btn:hover:not(:disabled) {
            border-color: #00875a;
            color: #00875a;
        }
        .vet-page-nav-btn:disabled {
            opacity: 0.35;
            cursor: not-allowed;
        }
        .vet-card-semanal {
            padding: 22px;
        }
        .vet-semanal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
            flex-wrap: wrap;
            gap: 12px;
        }
        .vet-semanal-title {
            font-size: 17px;
            font-weight: 700;
            color: #1e293b;
            margin: 0;
        }
        .dark .vet-semanal-title {
            color: #f8fafc;
        }
        .vet-semanal-nav {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .vet-semanal-range {
            font-size: 13.5px;
            font-weight: 600;
            color: #64748b;
        }
        .dark .vet-semanal-range {
            color: #94a3b8;
        }
        .vet-nav-arrows {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .vet-nav-btn {
            height: 30px;
            padding: 0 10px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            color: #475569;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.15s ease;
        }
        .dark .vet-nav-btn {
            background: #182234;
            border-color: rgba(255, 255, 255, 0.1);
            color: #cbd5e1;
        }
        .vet-nav-btn:hover {
            border-color: #00875a;
            color: #00875a;
        }
        .dark .vet-nav-btn:hover {
            border-color: #10b981;
            color: #10b981;
        }
        .vet-week-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            border: 1px solid #f1f5f9;
            border-radius: 16px;
            overflow: hidden;
            background: #ffffff;
        }
        .dark .vet-week-grid {
            border-color: rgba(255, 255, 255, 0.06);
            background: #1e293b;
        }
        @media (max-width: 900px) {
            .vet-week-grid {
                display: flex;
                overflow-x: auto;
            }
            .vet-day-col {
                min-width: 140px;
            }
        }
        .vet-day-col {
            border-right: 1px solid #f1f5f9;
            min-height: 220px;
            display: flex;
            flex-direction: column;
            cursor: pointer;
            transition: background 0.15s;
        }
        .dark .vet-day-col {
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-day-col:last-child {
            border-right: none;
        }
        .vet-day-col:hover {
            background: #fafbfc;
        }
        .dark .vet-day-col:hover {
            background: rgba(255, 255, 255, 0.02);
        }
        .vet-day-col.is-today {
            background: #f7fdfa;
        }
        .dark .vet-day-col.is-today {
            background: rgba(0, 135, 90, 0.04);
        }
        .vet-day-header {
            padding: 12px 8px;
            text-align: center;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }
        .dark .vet-day-header {
            border-color: rgba(255, 255, 255, 0.06);
        }
        .vet-day-name {
            font-size: 11px;
            font-weight: 700;
            color: #94a3b8;
            letter-spacing: 0.05em;
        }
        .vet-day-number {
            font-size: 14px;
            font-weight: 700;
            color: #334155;
            width: 28px;
            height: 28px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dark .vet-day-number {
            color: #cbd5e1;
        }
        .vet-day-number.today-pill {
            background: #00875a;
            color: #ffffff;
            border-radius: 50%;
        }
        .vet-day-events {
            padding: 8px 6px;
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1;
        }
        .vet-event-card {
            padding: 7px 9px;
            border-radius: 9px;
            border-left-width: 3.5px;
            border-left-style: solid;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
            cursor: pointer;
            transition: transform 0.12s ease, box-shadow 0.12s ease;
        }
        .vet-event-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.08);
        }
        .vet-event-time-client {
            font-size: 11px;
            font-weight: 700;
            display: flex;
            gap: 4px;
            align-items: center;
        }
        .vet-event-service {
            font-size: 10px;
            opacity: 0.85;
            margin-top: 1px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
    </style>

    <div class="salonesgo-container">

        <!-- BARRA SUPERIOR VETSYSTEMSAAS / NUVEX (SIEMPRE VISIBLE) -->
        <div class="vet-header-wrap">
            <div>
                <h1 class="vet-title">Citas</h1>
                <p class="vet-subtitle">Gestión y programación de citas y tratamientos</p>
            </div>
            <div class="vet-header-actions">
                <!-- Selector Segmentado de Vistas -->
                <div class="vet-pill-segmented">
                    <a href="{{ \App\Filament\Resources\AppointmentResource::getUrl('index') }}" class="vet-pill-btn">
                        Lista
                    </a>
                    <button type="button" wire:click="setViewMode('hibrido')" class="vet-pill-btn {{ $viewMode === 'hibrido' ? 'active' : '' }}">
                        Calendario
                    </button>
                    <button type="button" wire:click="setViewMode('month')" class="vet-pill-btn {{ $viewMode === 'month' ? 'active' : '' }}">
                        Mes
                    </button>
                    <button type="button" wire:click="setViewMode('week')" class="vet-pill-btn {{ $viewMode === 'week' ? 'active' : '' }}">
                        Semana
                    </button>
                </div>

                <!-- Botón Filtros -->
                <button type="button" wire:click="toggleFilters" class="vet-filter-btn {{ $showFilters ? 'active' : '' }}">
                    <svg style="width: 15px; height: 15px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span>Filtros</span>
                    @if($statusFilter !== 'all' || $serviceFilter !== 'all')
                        <span style="width: 7px; height: 7px; border-radius: 50%; background: #00875a; display: inline-block;"></span>
                    @endif
                </button>

                <!-- Botón Nueva Cita -->
                <button type="button" wire:click="mountAction('newAppointment')" class="vet-btn-primary">
                    <svg style="width: 15px; height: 15px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/>
                    </svg>
                    <span>+ Nueva Cita</span>
                </button>
            </div>
        </div>

        <!-- BARRA DESPLEGABLE DE FILTROS -->
        @if($showFilters)
            <div class="vet-filters-bar">
                <div style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #475569;">
                    <span>Estado:</span>
                    <select wire:model.live="statusFilter" class="filter-select-input" style="padding: 6px 12px; font-size: 12.5px; border-radius: 10px; border: 1px solid #cbd5e1;">
                        <option value="all">Todas las Citas</option>
                        <option value="CONFIRMED">Confirmadas</option>
                        <option value="PENDING_VERIFICATION">Pendientes Nequi</option>
                        <option value="PENDING_DEPOSIT">Pendientes Abono</option>
                        <option value="COMPLETED">Completadas</option>
                    </select>
                </div>

                <div style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #475569;">
                    <span>Servicio:</span>
                    <select wire:model.live="serviceFilter" class="filter-select-input" style="padding: 6px 12px; font-size: 12.5px; border-radius: 10px; border: 1px solid #cbd5e1;">
                        <option value="all">Todos los Servicios</option>
                        @foreach($services as $svc)
                            <option value="{{ $svc->id }}">{{ $svc->name }}</option>
                        @endforeach
                    </select>
                </div>

                @if($statusFilter !== 'all' || $serviceFilter !== 'all')
                    <button type="button" wire:click="$set('statusFilter', 'all'); $set('serviceFilter', 'all');" style="padding: 6px 12px; font-size: 12px; border-radius: 8px; background: #fee2e2; color: #991b1b; border: none; cursor: pointer; font-weight: 600;">
                        Limpiar Filtros
                    </button>
                @endif
            </div>
        @endif

        @if($viewMode === 'hibrido')
            <!-- ==============================================================
                 VISTA HÍBRIDA OFICIAL SOLICITADA EN EL CAPTURE
                 ============================================================== -->
            
            <!-- SECCIÓN MEDIA: DOS COLUMNAS (HOY/RECORDATORIO + TABLA CITAS DE HOY) -->
            <div class="vet-middle-grid">
                
                <!-- COLUMNA IZQUIERDA: RESUMEN HOY + SPOTLIGHT CARD RECORDATORIO -->
                <div class="vet-left-col">
                    
                    <!-- Tarjeta HOY -->
                    <div class="vet-card vet-card-hoy">
                        <div class="vet-card-header-label">HOY</div>
                        <div class="vet-stat-list">
                            <div class="vet-stat-row">
                                <span class="vet-stat-name">Confirmadas</span>
                                <span class="vet-stat-badge badge-emerald">{{ str_pad($data['todayConfirmed'], 2, '0', STR_PAD_LEFT) }}</span>
                            </div>
                            <div class="vet-stat-row">
                                <span class="vet-stat-name">Pendientes</span>
                                <span class="vet-stat-badge badge-amber">{{ str_pad($data['todayPending'], 2, '0', STR_PAD_LEFT) }}</span>
                            </div>
                            <div class="vet-stat-row">
                                <span class="vet-stat-name">Canceladas</span>
                                <span class="vet-stat-badge badge-rose">{{ str_pad($data['todayCancelled'], 2, '0', STR_PAD_LEFT) }}</span>
                            </div>
                        </div>
                    </div>

                    <!-- Tarjeta Recordatorio (Spotlight Card) -->
                    <div class="vet-card-spotlight">
                        <div class="vet-spotlight-watermark">
                            <svg fill="currentColor" viewBox="0 0 24 24">
                                <path d="M19 4h-1V2h-2v2H8V2H6v2H5c-1.11 0-1.99.9-1.99 2L3 20a2 2 0 002 2h14c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 16H5V9h14v11z"/>
                            </svg>
                        </div>
                        <div class="vet-spotlight-content">
                            <div>
                                <h3 class="vet-spotlight-title">Recordatorio</h3>
                                @if($data['todaySpotlight'])
                                    <p class="vet-spotlight-body" style="margin-top: 8px;">
                                        {{ $data['todaySpotlight']->service?->name ?? 'Cita programada' }} para {{ $data['todaySpotlight']->client_name }} a las {{ $data['todaySpotlight']->formatted_start_time }}
                                    </p>
                                @else
                                    <p class="vet-spotlight-body" style="margin-top: 8px;">
                                        No hay más citas pendientes agendadas para el día de hoy.
                                    </p>
                                @endif
                            </div>
                            <div>
                                @if($data['todaySpotlight'])
                                    <button type="button" 
                                            wire:click="selectAppointment({{ $data['todaySpotlight']->id }})" 
                                            class="vet-spotlight-btn">
                                        Ver Detalles
                                    </button>
                                @else
                                    <button type="button" 
                                            wire:click="mountAction('newAppointment')" 
                                            class="vet-spotlight-btn">
                                        + Nueva Cita
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>

                </div>

                <!-- COLUMNA DERECHA: TABLA DE CITAS DE HOY -->
                <div class="vet-card vet-table-card">
                    <div class="vet-table-header-title">
                        <span class="vet-table-title-text">Citas de Hoy</span>
                        <span class="vet-table-header-sub">{{ $data['todayTotal'] }} citas registradas hoy</span>
                    </div>

                    <div class="vet-table-responsive">
                        <table class="vet-table">
                            <thead>
                                <tr>
                                    <th>HORA</th>
                                    <th>CLIENTA / CLIENTE</th>
                                    <th>CONTACTO / TEL</th>
                                    <th>SERVICIO</th>
                                    <th>ESTADO</th>
                                    <th style="text-align: right;">ACCIONES</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($data['todayAppointments'] as $apt)
                                    @php
                                        $statusVal = $apt->status->value ?? 'CONFIRMED';
                                    @endphp
                                    <tr wire:click="selectAppointment({{ $apt->id }})" class="vet-table-row">
                                        <td style="font-weight: 700; color: #334155; white-space: nowrap; font-size: 13px;">
                                            {{ $apt->formatted_start_time }}
                                        </td>
                                        <td>
                                            <div style="display: flex; align-items: center; gap: 10px;">
                                                <div style="width: 32px; height: 32px; border-radius: 50%; background: #e6f7f0; color: #00875a; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 12px; flex-shrink: 0;">
                                                    {{ strtoupper(substr($apt->client_name, 0, 1)) }}
                                                </div>
                                                <div>
                                                    <div style="font-weight: 700; color: #1e293b; font-size: 13.5px;">
                                                        {{ $apt->client_name }}
                                                    </div>
                                                    @if($apt->notes)
                                                        <div style="font-size: 11px; color: #94a3b8; max-width: 170px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                                            {{ $apt->notes }}
                                                        </div>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td style="font-size: 12.5px; color: #475569;">
                                            @if($apt->client_phone)
                                                <a href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $apt->client_phone) }}" 
                                                   target="_blank" 
                                                   wire:click.stop 
                                                   style="color: inherit; text-decoration: none; font-weight: 500;"
                                                   title="Escribir por WhatsApp">
                                                    {{ $apt->client_phone }}
                                                </a>
                                            @else
                                                <span style="color: #cbd5e1;">-</span>
                                            @endif
                                        </td>
                                        <td style="font-size: 13px; font-weight: 500; color: #334155;">
                                            {{ $apt->service?->name ?? 'Servicio' }}
                                        </td>
                                        <td>
                                            @if($statusVal === 'CONFIRMED')
                                                <span class="vet-pill-status pill-status-confirmed">
                                                    <span class="status-dot dot-confirmed"></span> Confirmado
                                                </span>
                                            @elseif($statusVal === 'PENDING_VERIFICATION' || $statusVal === 'PENDING_DEPOSIT')
                                                <span class="vet-pill-status pill-status-pending">
                                                    <span class="status-dot dot-pending"></span> Pendiente
                                                </span>
                                            @elseif($statusVal === 'CANCELLED')
                                                <span class="vet-pill-status pill-status-cancelled">
                                                    <span class="status-dot dot-cancelled"></span> Cancelado
                                                </span>
                                            @elseif($statusVal === 'COMPLETED')
                                                <span class="vet-pill-status pill-status-completed">
                                                    <span class="status-dot dot-completed"></span> Completado
                                                </span>
                                            @else
                                                <span class="vet-pill-status">
                                                    {{ $apt->status->label() }}
                                                </span>
                                            @endif
                                        </td>
                                        <td style="text-align: right;" wire:click.stop>
                                            <button type="button" 
                                                    wire:click="selectAppointment({{ $apt->id }})" 
                                                    style="background: transparent; border: none; padding: 4px; cursor: pointer; color: #94a3b8; border-radius: 6px;"
                                                    title="Ver detalles">
                                                <svg style="width: 18px; height: 18px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2z" />
                                                </svg>
                                            </button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" style="text-align: center; padding: 36px 16px; color: #94a3b8; font-size: 13px;">
                                            No hay citas registradas para hoy en este filtro.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <!-- FOOTER TABLA CON PAGINACIÓN -->
                    <div class="vet-table-footer">
                        <span class="vet-footer-text">
                            Mostrando {{ count($data['todayAppointments']) }} de {{ $data['todayTotal'] }} citas hoy
                        </span>
                        <div class="vet-pagination-group">
                            <button type="button" 
                                    wire:click="prevTodayPage" 
                                    @if($todayPage <= 1) disabled @endif
                                    class="vet-page-nav-btn"
                                    title="Página anterior">
                                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7" />
                                </svg>
                            </button>
                            <span style="font-size: 12px; font-weight: 700; color: #64748b;">
                                {{ $todayPage }} / {{ $data['todayMaxPages'] }}
                            </span>
                            <button type="button" 
                                    wire:click="nextTodayPage({{ $data['todayMaxPages'] }})" 
                                    @if($todayPage >= $data['todayMaxPages']) disabled @endif
                                    class="vet-page-nav-btn"
                                    title="Página siguiente">
                                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

            </div>

            <!-- SECCIÓN INFERIOR: CALENDARIO SEMANAL COMPLETO -->
            <div class="vet-card vet-card-semanal">
                <div class="vet-semanal-header">
                    <div>
                        <h2 class="vet-semanal-title">Calendario Semanal</h2>
                    </div>
                    <div class="vet-semanal-nav">
                        <span class="vet-semanal-range">{{ $data['title'] }}</span>
                        <div class="vet-nav-arrows">
                            <button type="button" wire:click="previousPeriod" class="vet-nav-btn" title="Semana anterior">
                                <svg style="width: 13px; height: 13px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7" />
                                </svg>
                            </button>
                            <button type="button" wire:click="goToToday" class="vet-nav-btn" style="padding: 0 10px; font-weight: 700;" title="Ir a hoy">
                                Hoy
                            </button>
                            <button type="button" wire:click="nextPeriod" class="vet-nav-btn" title="Semana siguiente">
                                <svg style="width: 13px; height: 13px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Grid de 7 Columnas de Días (LUN a DOM) -->
                <div class="vet-week-grid">
                    @foreach($data['days'] as $day)
                        <div class="vet-day-col {{ $day['isToday'] ? 'is-today' : '' }}" wire:click="openDayModal('{{ $day['date'] }}')">
                            <!-- Cabecera de Día -->
                            <div class="vet-day-header">
                                <span class="vet-day-name">{{ strtoupper($day['dayName']) }}</span>
                                <span class="vet-day-number {{ $day['isToday'] ? 'today-pill' : '' }}">
                                    {{ $day['dayNumber'] }}
                                </span>
                            </div>

                            <!-- Listado de Citas del Día -->
                            <div class="vet-day-events">
                                @forelse($day['appointments'] as $apt)
                                    @php
                                        $theme = $apt->service_theme ?? \App\Filament\Pages\AppointmentCalendarPage::getServiceTheme($apt->service, $apt->service_id);
                                    @endphp
                                    <div wire:click.stop="selectAppointment({{ $apt->id }})" 
                                         class="vet-event-card"
                                         style="background-color: {{ $theme['bg'] ?? '#f0fdf4' }}; border-left-color: {{ $theme['stripe'] ?? '#00875a' }};"
                                         title="{{ $apt->service?->name }} • {{ $apt->client_name }} ({{ $apt->formatted_start_time }})">
                                        <div class="vet-event-time-client" style="color: {{ $theme['text_title'] ?? '#065f46' }};">
                                            <span>{{ $apt->formatted_start_time }}</span>
                                            <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">- {{ $apt->client_name }}</span>
                                        </div>
                                        <div class="vet-event-service" style="color: {{ $theme['text_sub'] ?? '#047857' }};">
                                            {{ $apt->service?->name ?? 'Servicio' }}
                                        </div>
                                    </div>
                                @empty
                                    <div class="vet-day-empty"></div>
                                @endforelse
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

        @else
            <!-- 2-COLUMN MAIN WORKSPACE -->
            <div class="salonesgo-grid-layout">
            
            <!-- LEFT CONTROL & FILTERS PANEL (ORGANIZED SAAS CARDS) -->
            <div class="salonesgo-left-panel">
                <!-- Primary Action Button -->
                <button wire:click="mountAction('newAppointment')" type="button" class="btn-nueva-reserva">
                    <svg style="width: 16px; height: 16px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/>
                    </svg>
                    <span>Nueva Reserva</span>
                </button>

                <!-- 1. Filter Card: Estado de Citas -->
                <div class="filter-card">
                    <div class="filter-card-header">
                        <span class="filter-card-title">Estado de Citas</span>
                        <span class="filter-card-badge">{{ $data['totalAppointments'] }} Total</span>
                    </div>

                    <div class="filter-pills-container">
                        <button wire:click="$set('statusFilter', 'all')" 
                                type="button"
                                class="filter-pill-btn {{ $statusFilter === 'all' ? 'active-filter' : '' }}">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span style="width: 8px; height: 8px; border-radius: 50%; background: #64748b; display: inline-block;"></span>
                                <span>Todas</span>
                            </div>
                            <span class="filter-count-badge">{{ $data['totalAppointments'] }}</span>
                        </button>

                        <button wire:click="$set('statusFilter', 'confirmed')" 
                                type="button"
                                class="filter-pill-btn {{ $statusFilter === 'confirmed' ? 'active-filter' : '' }}">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span style="width: 8px; height: 8px; border-radius: 50%; background: #0d9488; display: inline-block;"></span>
                                <span>Confirmadas</span>
                            </div>
                            <span class="filter-count-badge count-emerald">{{ $data['confirmedCount'] }}</span>
                        </button>

                        <button wire:click="$set('statusFilter', 'pending_verification')" 
                                type="button"
                                class="filter-pill-btn {{ $statusFilter === 'pending_verification' ? 'active-filter' : '' }}">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span style="width: 8px; height: 8px; border-radius: 50%; background: #f59e0b; display: inline-block;"></span>
                                <span>Pendientes Nequi</span>
                            </div>
                            <span class="filter-count-badge count-amber">{{ $data['pendingCount'] }}</span>
                        </button>
                    </div>
                </div>

                <!-- 2. Filter Card: Tratamiento / Servicio -->
                <div class="filter-card">
                    <div class="filter-card-header">
                        <span class="filter-card-title">Tratamiento</span>
                        <span class="filter-card-badge">{{ count($services) }} Serv.</span>
                    </div>

                    <div class="filter-select-wrapper">
                        <select wire:model.live="serviceFilter" class="filter-select-input">
                            <option value="all">Todos los Servicios ({{ $data['totalAppointments'] }})</option>
                            @foreach($services as $svc)
                                <option value="{{ $svc->id }}">{{ $svc->name }} ({{ $svc->duration_minutes }}m)</option>
                            @endforeach
                        </select>
                    </div>

                    @if($serviceFilter !== 'all')
                        <button wire:click="$set('serviceFilter', 'all')" type="button" class="reset-filter-btn">
                            Restablecer a todos los servicios
                        </button>
                    @endif
                </div>

                <!-- 3. Summary Card: Actividad de la Agenda -->
                <div class="filter-card">
                    <div class="filter-card-header">
                        <span class="filter-card-title">Resumen de Agenda</span>
                    </div>
                    
                    <div class="agenda-mini-stats">
                        <div class="mini-stat-row">
                            <span class="stat-label">Citas del Período:</span>
                            <span class="stat-value">{{ $data['totalAppointments'] }}</span>
                        </div>
                        <div class="mini-stat-row">
                            <span class="stat-label">Por Validar:</span>
                            <span class="stat-value" style="color: #d97706; font-weight: 800;">{{ $data['pendingCount'] }}</span>
                        </div>
                        <div class="mini-stat-row">
                            <span class="stat-label">Confirmadas:</span>
                            <span class="stat-value" style="color: #0d9488; font-weight: 800;">{{ $data['confirmedCount'] }}</span>
                        </div>
                    </div>
                </div>

            </div>

            <!-- RIGHT CALENDAR WORKSPACE -->
            <div class="salonesgo-calendar-panel">
                
                <!-- Toolbar: Nav, Title, Views -->
                <div class="cal-header-bar">
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <div class="cal-nav-group">
                            <button wire:click="previousPeriod" type="button" class="cal-nav-btn" title="Período anterior" aria-label="Anterior">
                                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7"/>
                                </svg>
                            </button>
                            <button wire:click="nextPeriod" type="button" class="cal-nav-btn" title="Período siguiente" aria-label="Siguiente">
                                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7"/>
                                </svg>
                            </button>
                            <button wire:click="goToToday" type="button" class="cal-today-pill" title="Ir a la fecha de hoy">
                                Hoy
                            </button>
                        </div>

                        <!-- Selector rápido de fecha específica -->
                        <input type="date" 
                               wire:model.live="currentDate" 
                               class="cal-date-picker-input"
                               title="Seleccionar un día específico">
                    </div>

                    <h2 class="cal-month-title">
                        {{ $data['title'] }}
                    </h2>

                    <div class="cal-view-group">
                        <button wire:click="setViewMode('month')" type="button" class="cal-view-btn {{ $viewMode === 'month' ? 'active' : '' }}">
                            Mes
                        </button>
                        <button wire:click="setViewMode('week')" type="button" class="cal-view-btn {{ $viewMode === 'week' ? 'active' : '' }}">
                            Semana
                        </button>
                        <button wire:click="setViewMode('day')" type="button" class="cal-view-btn {{ $viewMode === 'day' ? 'active' : '' }}">
                            Día
                        </button>
                    </div>
                </div>

                <!-- MONTH VIEW TABLE -->
                @if($viewMode === 'month')
                    <div class="month-scroll-wrapper">
                        <table class="salonesgo-month-table">
                            <thead>
                                <tr>
                                    <th>LUN</th>
                                    <th>MAR</th>
                                    <th>MIÉ</th>
                                    <th>JUE</th>
                                    <th>VIE</th>
                                    <th>SÁB</th>
                                    <th>DOM</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php
                                    $dayChunks = array_chunk($data['days'], 7);
                                @endphp
                                @foreach($dayChunks as $week)
                                    <tr>
                                        @foreach($week as $day)
                                            <td wire:click="openDayModal('{{ $day['date'] }}')"
                                                class="month-day-cell {{ !$day['isCurrentMonth'] ? 'out-month' : '' }} {{ $day['isToday'] ? 'today-cell' : '' }}"
                                                title="Clic para ver listado completo de citas del {{ $day['fullDayName'] }}">
                                                <div class="day-header-num">
                                                    <span class="day-num-text">
                                                        {{ $day['dayNumber'] }}
                                                    </span>

                                                    @if(count($day['appointments']) > 0)
                                                        <span class="day-count-badge" title="{{ count($day['appointments']) }} citas agendadas">
                                                            {{ count($day['appointments']) }} {{ count($day['appointments']) === 1 ? 'cita' : 'citas' }}
                                                        </span>
                                                    @endif
                                                </div>

                                                <!-- Appointment Chips -->
                                                <div style="display: flex; flex-direction: column; gap: 3px; max-height: 80px; overflow-y: auto;">
                                                    @foreach($day['appointments'] as $aptIndex => $apt)
                                                        @php
                                                            $pillColors = ['pill-purple', 'pill-blue', 'pill-rose', 'pill-amber', 'pill-emerald'];
                                                            $pillClass = $pillColors[$aptIndex % count($pillColors)];
                                                        @endphp
                                                         <div wire:click.stop="selectAppointment({{ $apt->id }})" 
                                                             class="salonesgo-event-pill {{ $pillClass }}"
                                                             title="{{ $apt->service?->name }} • {{ $apt->client_name }}">
                                                            <span style="font-size: 9px; opacity: 0.9;">{{ $apt->formatted_start_time }}</span>
                                                            <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">{{ $apt->client_name }}</span>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <!-- GOOGLE CALENDAR TIME GRID (WEEK & DAY VIEWS) -->
                @if($viewMode === 'week' || $viewMode === 'day')
                    @php
                        $displayDays = $viewMode === 'day' ? array_slice($data['days'], 0, 1) : $data['days'];
                    @endphp
                    <div class="gcal-wrapper">
                        <!-- Top Header Row (Sticky Days) -->
                        <div class="gcal-header-row">
                            <div class="gcal-corner-cell">
                                <span class="gcal-timezone-label">GMT-05</span>
                            </div>
                            <div class="gcal-days-header-container">
                                @foreach($displayDays as $day)
                                    <div wire:click="selectDate('{{ $day['date'] }}', 'day')"
                                         class="gcal-day-header-cell {{ $day['isToday'] ? 'is-today' : '' }}"
                                         title="Clic para ver agenda detallada del {{ $day['fullDayName'] }}">
                                        <span class="gcal-day-abbr">{{ strtoupper($day['dayName']) }}</span>
                                        <div class="gcal-day-badge">
                                            <span>{{ $day['dayNumber'] }}</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <!-- Scrollable Time Grid Body -->
                        <div class="gcal-scroll-body">
                            <!-- Left Time Axis (7 AM to 8 PM) -->
                            <div class="gcal-time-axis-col">
                                @foreach($data['hours'] as $h)
                                    <div class="gcal-time-axis-slot">
                                        <span>{{ $h['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>

                            <!-- Day Columns -->
                            <div class="gcal-grid-columns">
                                @foreach($displayDays as $day)
                                    <div class="gcal-day-column {{ $day['isToday'] ? 'today-col' : '' }}">
                                        <!-- Horizontal Grid Lines -->
                                        <div class="gcal-grid-lines">
                                            @foreach($data['hours'] as $h)
                                                <div class="gcal-hour-grid-row"
                                                     wire:click="mountAction('newAppointment', { date: '{{ $day['date'] }}', start_time: '{{ $h['time24'] ?? ($h['hour24'] ?? '08:00') }}' })"
                                                     title="Agendar nueva cita el {{ $day['date'] }} a las {{ $h['label'] }}">
                                                    <div class="gcal-half-hour-line"></div>
                                                </div>
                                            @endforeach
                                        </div>

                                        <!-- Red Current Time Indicator (if today) -->
                                        @if($day['isToday'] && !is_null($data['nowTopPx']))
                                            <div class="gcal-now-line" style="top: {{ $data['nowTopPx'] }}px;">
                                                <div class="gcal-now-dot"></div>
                                            </div>
                                        @endif

                                        <!-- Blocked Slots -->
                                        @foreach($day['blockedSlots'] as $block)
                                            <div class="gcal-blocked-slot"
                                                 style="top: {{ $block->calendar_top }}px; height: {{ $block->calendar_height }}px;"
                                                 title="Horario bloqueado: {{ $block->reason ?: 'No disponible' }}">
                                                <span>{{ $block->reason ?: 'Horario Bloqueado' }}</span>
                                            </div>
                                        @endforeach

                                        <!-- Event Cards (Google Calendar Distinctive Service Themes) -->
                                        @foreach($day['appointments'] as $apt)
                                            @php
                                                $theme = $apt->service_theme ?? \App\Filament\Pages\AppointmentCalendarPage::getServiceTheme($apt->service, $apt->service_id);
                                                $leftPct = $apt->calendar_left_pct ?? 0;
                                                $widthPct = $apt->calendar_width_pct ?? 100;
                                            @endphp
                                            <div wire:click.stop="selectAppointment({{ $apt->id }})"
                                                 class="gcal-event-card {{ $theme['theme'] }} status-{{ $apt->status->value }}"
                                                 style="top: {{ $apt->calendar_top }}px; height: {{ $apt->calendar_height }}px; left: calc({{ $leftPct }}% + 2px); width: calc({{ $widthPct }}% - 4px); background-color: {{ $theme['bg'] }}; border-color: {{ $theme['border'] }}; border-left-color: {{ $theme['stripe'] }} !important;"
                                                 title="{{ $apt->service?->name }} • {{ $apt->client_name }} ({{ $apt->formatted_time_range }})">
                                                
                                                <div class="gcal-event-header">
                                                    <span class="gcal-event-title" style="color: {{ $theme['text_title'] }};">
                                                        {{ $apt->service?->name ?? 'Servicio' }}
                                                    </span>
                                                    @if($apt->calendar_height >= 48)
                                                        <span class="gcal-service-badge" style="background-color: {{ $theme['badge_bg'] }}; color: {{ $theme['badge_text'] }};">
                                                            {{ $theme['category_name'] }}
                                                        </span>
                                                    @endif
                                                </div>

                                                <div class="gcal-event-subtitle" style="color: {{ $theme['text_sub'] }};">
                                                    <span class="gcal-time-pill">{{ $apt->formatted_time_range }}</span>
                                                    <span class="gcal-client-name">• {{ $apt->client_name }}</span>
                                                </div>

                                                @if($apt->calendar_height >= 75 && !empty($apt->deposit_amount))
                                                    <div style="color: {{ $theme['text_sub'] }}; opacity: 0.85; font-size: 10px; font-weight: 700; margin-top: 1px;">
                                                        <span>Abono: ${{ number_format($apt->deposit_amount, 0, ',', '.') }}</span>
                                                        @if($apt->status->value === 'pending_verification')
                                                            <span style="color: #d97706; font-weight: 800;"> • Validar Nequi</span>
                                                        @endif
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif

            </div>

        </div>
        @endif

    </div>

    <!-- DETAIL MODAL (CIERRA SAAS NODE STYLE) -->
    @if($showDetailModal && $selectedApt)
        <div class="cal-modal-overlay" wire:keydown.escape="closeModal">
            <div class="cal-modal-container">
                <!-- Header Cierra -->
                <div class="cierra-modal-header">
                    <div class="cierra-header-left">
                        <div class="cierra-icon-box">
                            <svg style="width: 20px; height: 20px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <div class="cierra-header-info">
                            <div class="cierra-header-title-row">
                                <h3 class="cierra-header-title">Cita #{{ $selectedApt->appointment_number }}</h3>
                                <span class="cierra-status-pill {{ $selectedApt->status->value }}">
                                    <span style="width: 6px; height: 6px; border-radius: 50%; background: currentColor; display: inline-block;"></span>
                                    <span>{{ $selectedApt->status->label() }}</span>
                                </span>
                            </div>
                            <span class="cierra-header-sub">{{ $selectedApt->client_name }}</span>
                        </div>
                    </div>
                    <button wire:click="closeModal" type="button" class="cierra-modal-close">✕</button>
                </div>

                <!-- Body (Concise, Ordered & Structured) -->
                <div class="cierra-modal-body">
                    
                    <!-- 1. Clienta & Servicio Box -->
                    <div class="cierra-section-box">
                        <div class="cierra-section-header">
                            <span>Reserva & Clienta</span>
                            <a href="https://wa.me/57{{ $selectedApt->client_phone }}?text={{ urlencode('Hola ' . $selectedApt->client_name . ', te escribimos de Paola Aguilera Belleza sobre tu cita #' . $selectedApt->appointment_number) }}" 
                               target="_blank" 
                               style="color: #0d9488; font-weight: 700; text-decoration: none; display: flex; align-items: center; gap: 4px; font-size: 11px;">
                                WhatsApp: +57 {{ $selectedApt->client_phone }}
                            </a>
                        </div>
                        <div style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px;">
                            <div>
                                <div style="font-weight: 800; font-size: 14px; color: #0f172a;">{{ $selectedApt->service?->name }}</div>
                                <div style="font-size: 11px; color: #64748b; font-weight: 600;">{{ $selectedApt->service?->category ? ($selectedApt->service->category instanceof \App\Enums\ServiceCategory ? $selectedApt->service->category->label() : $selectedApt->service->category) . ' • ' : '' }}{{ $selectedApt->service?->duration_minutes }} min</div>
                            </div>
                            <div style="text-align: right;">
                                <div style="font-size: 11px; font-weight: 700; color: #64748b;">TOTAL</div>
                                <div style="font-weight: 800; font-size: 14px; color: #0f172a;">${{ number_format($selectedApt->service?->price ?: $selectedApt->total_amount, 0, ',', '.') }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Programación (Fecha & Horario) -->
                    <div class="cierra-section-box">
                        <div class="cierra-section-header">
                            <span>Fecha & Horario Programado</span>
                        </div>
                        <div style="display: flex; align-items: center; justify-content: space-between; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px;">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <div style="background: #e6f7f2; color: #0d9488; font-weight: 800; padding: 6px 10px; border-radius: 8px; font-size: 12px;">
                                    {{ $selectedApt->appointment_date->format('d/m/Y') }}
                                </div>
                                <div>
                                    <div style="font-size: 13px; font-weight: 800; color: #0f172a;">
                                        {{ $selectedApt->formatted_time_range }}
                                    </div>
                                    <div style="font-size: 10px; color: #64748b;">Horario confirmado en agenda</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 3. Liquidación Financiera en 3 Pastillas -->
                    @php
                        $statusVal = strtoupper($selectedApt->status instanceof \App\Enums\AppointmentStatus ? $selectedApt->status->value : (string)($selectedApt->status ?? ''));
                        $isPendingVerif = ($statusVal === 'PENDING_VERIFICATION');
                        $isConfirmed = ($statusVal === 'CONFIRMED');
                    @endphp
                    <div class="cierra-finance-grid">
                        <div class="cierra-finance-box">
                            <div class="cierra-finance-label">Valor Servicio</div>
                            <div class="cierra-finance-val">${{ number_format($selectedApt->service?->price ?: $selectedApt->total_amount, 0, ',', '.') }}</div>
                        </div>
                        <div class="cierra-finance-box {{ $isPendingVerif ? 'highlight-purple' : 'highlight' }}" style="{{ $isPendingVerif ? 'background: #faf5ff; border-color: #e9d5ff;' : '' }}">
                            <div class="cierra-finance-label" style="{{ $isPendingVerif ? 'color: #7e22ce;' : 'color: #0d9488;' }}">
                                {{ $isPendingVerif ? 'Abono a Validar' : 'Abono Recibido' }}
                            </div>
                            <div class="cierra-finance-val {{ $isPendingVerif ? '' : 'green' }}" style="{{ $isPendingVerif ? 'color: #7e22ce;' : '' }}">
                                ${{ number_format($selectedApt->deposit_amount ?: $selectedApt->deposit_paid, 0, ',', '.') }}
                            </div>
                        </div>
                        <div class="cierra-finance-box">
                            <div class="cierra-finance-label">{{ $isPendingVerif ? 'Saldo al Confirmar' : 'Saldo Pendiente' }}</div>
                            <div class="cierra-finance-val">${{ number_format($selectedApt->balance_due, 0, ',', '.') }}</div>
                        </div>
                    </div>

                    <!-- 4. Sección de Comprobante Nequi Directa -->
                    @if($isPendingVerif || $selectedApt->deposit_proof_image)
                        @php
                            $proofUrl = $selectedApt->deposit_proof_image ? asset('storage/' . $selectedApt->deposit_proof_image) : null;
                        @endphp
                        <div class="cierra-section-box" style="background: #faf5ff; border-color: #f3e8ff;">
                            <div class="cierra-section-header">
                                <span style="color: #7e22ce; font-weight: 700;">Comprobante de Transferencia Nequi</span>
                                @if($proofUrl)
                                    <a href="{{ $proofUrl }}" target="_blank" 
                                       style="color: #7e22ce; font-weight: 700; text-decoration: none; font-size: 11px;">
                                        Ver tamaño completo
                                    </a>
                                @endif
                            </div>

                            @if($proofUrl)
                                <div style="background: #0f172a; padding: 8px; border-radius: 10px; text-align: center;">
                                    <img src="{{ $proofUrl }}" 
                                         style="max-height: 200px; max-width: 100%; border-radius: 6px; margin: 0 auto; display: block; object-fit: contain;" 
                                         alt="Comprobante Nequi"
                                         onerror="this.onerror=null; this.src='/storage/samples/comprobante_nequi_muestra.png';">
                                </div>
                            @else
                                <div style="background: #ffffff; border: 1px dashed #d8b4fe; border-radius: 10px; padding: 12px; text-align: center; color: #7e22ce; font-size: 11px;">
                                    No se adjunto archivo de comprobante.
                                </div>
                            @endif

                            @if($isPendingVerif)
                                <div style="margin-top: 8px;">
                                    <input type="text" 
                                           wire:model="verificationNotes" 
                                           placeholder="Notas de validación interna (opcional)..." 
                                           style="width: 100%; border: 1px solid #e9d5ff; border-radius: 8px; font-size: 12px; padding: 7px 10px; background: #ffffff; outline: none; color: #1e293b;">
                                </div>
                            @endif
                        </div>
                    @endif

                </div>

                <!-- Footer (Acciones Puntuales y Aprobación Directa) -->
                <div class="cierra-modal-footer">
                    <button wire:click="closeModal" type="button" class="cal-nav-btn" style="border: 1px solid #cbd5e1; background: white; font-size: 12px; padding: 8px 16px;">
                        Cerrar
                    </button>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        @if($isPendingVerif)
                            <button wire:click="rejectNequiDeposit({{ $selectedApt->id }})" type="button" 
                                    style="background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 800; cursor: pointer;">
                                Rechazar
                            </button>
                            <button wire:click="approveNequiDeposit({{ $selectedApt->id }})" type="button" class="btn-nueva-reserva" 
                                    style="padding: 8px 18px; font-size: 12px; background: #0d9488; color: white; border: none; font-weight: 800; border-radius: 10px; cursor: pointer;">
                                ✓ Aprobar Abono y Confirmar
                            </button>
                        @elseif($isConfirmed)
                            <button wire:click="cancelAppointment({{ $selectedApt->id }})" type="button" 
                                    style="background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 800; cursor: pointer;">
                                Cancelar Cita
                            </button>
                            <button wire:click="markAsCompleted({{ $selectedApt->id }})" type="button" class="btn-nueva-reserva" 
                                    style="padding: 8px 16px; font-size: 12px; background: #0d9488; color: white; border: none; font-weight: 800; border-radius: 10px; cursor: pointer;">
                                Marcar Completada
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- NEQUI VALIDATION MODAL (CIERRA SAAS NODE STYLE) -->
    @if($showNequiModal && $selectedApt)
        <div class="cal-modal-overlay" wire:keydown.escape="closeModal">
            <div class="cal-modal-container" style="max-width: 520px;">
                <!-- Header Cierra Purple -->
                <div class="cierra-modal-header purple-theme">
                    <div class="cierra-header-left">
                        <div class="cierra-icon-box purple">
                            <svg style="width: 20px; height: 20px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <div class="cierra-header-info">
                            <div class="cierra-header-title-row">
                                <h3 class="cierra-header-title">Validación de Abono Nequi</h3>
                                <span class="cierra-status-pill pending_verification">
                                    <span style="width: 6px; height: 6px; border-radius: 50%; background: currentColor; display: inline-block;"></span>
                                    <span>Por Verificar</span>
                                </span>
                            </div>
                            <span class="cierra-header-sub">#{{ $selectedApt->appointment_number }} • {{ $selectedApt->client_name }}</span>
                        </div>
                    </div>
                    <button wire:click="closeModal" type="button" class="cierra-modal-close">✕</button>
                </div>

                <!-- Body -->
                <div class="cierra-modal-body">
                    
                    <!-- Resumen Requerido -->
                    <div style="background: #fdf4ff; border: 1px solid #f0abfc; border-radius: 12px; padding: 10px 14px; display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-size: 11px; font-weight: 800; color: #86198f; text-transform: uppercase;">Monto de Abono Requerido:</span>
                        <span style="font-size: 15px; font-weight: 900; color: #86198f;">${{ number_format($selectedApt->deposit_amount, 0, ',', '.') }} COP</span>
                    </div>

                    <!-- Image Preview -->
                    <div style="background: #0f172a; padding: 10px; border-radius: 14px; text-align: center;">
                        @if($selectedApt->deposit_proof_image)
                            <img src="{{ asset('storage/' . $selectedApt->deposit_proof_image) }}" 
                                 style="max-height: 260px; max-width: 100%; border-radius: 8px; margin: 0 auto; display: block; object-fit: contain;" 
                                 alt="Comprobante Nequi">
                        @else
                            <p style="color: #94a3b8; font-size: 12px; padding: 20px;">No se encontró archivo adjunto.</p>
                        @endif
                    </div>

                    <!-- Notas -->
                    <textarea wire:model="verificationNotes" placeholder="Notas internas de validación (opcional)..." 
                              style="width: 100%; border: 1px solid #cbd5e1; border-radius: 10px; font-size: 12px; padding: 10px; outline: none;"></textarea>
                </div>

                <!-- Footer -->
                <div class="cierra-modal-footer">
                    <button wire:click="rejectNequiDeposit({{ $selectedApt->id }})" type="button" 
                            style="background: #fee2e2; color: #dc2626; border: none; padding: 9px 16px; border-radius: 10px; font-weight: 800; font-size: 12px; cursor: pointer;">
                        Rechazar
                    </button>
                    <button wire:click="approveNequiDeposit({{ $selectedApt->id }})" type="button" class="btn-nueva-reserva" 
                            style="padding: 9px 20px; font-size: 12px;">
                        Aprobar Abono y Confirmar
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- DAY APPOINTMENTS MODAL (LISTADO COMPLETO DEL DÍA) -->
    @if($showDayModal)
        @php
            $dayApts = $this->selectedDayAppointments;
            $dayTotal = $dayApts->count();
            $dayConfirmed = $dayApts->where('status', \App\Enums\AppointmentStatus::CONFIRMED)->count();
            $dayPending = $dayApts->where('status', \App\Enums\AppointmentStatus::PENDING_VERIFICATION)->count();
            $dayBalance = $dayApts->sum('balance_due');
            $formattedDayTitle = $this->selectedDayTitle;
        @endphp
        <div class="cal-modal-overlay" 
             x-data="{ showModal: true }" 
             x-show="showModal" 
             x-cloak 
             x-on:click.self="showModal = false; $wire.closeDayModal()"
             wire:keydown.escape="closeDayModal">
            <div class="cal-modal-container" style="max-width: 680px; width: 95%;">
                <!-- Header -->
                <div class="cierra-modal-header">
                    <div class="cierra-header-left">
                        <div class="cierra-icon-box" style="background: #0d9488;">
                            <svg style="width: 22px; height: 22px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <div class="cierra-header-info">
                            <div class="cierra-header-title-row">
                                <h3 class="cierra-header-title" style="font-size: 16px; text-transform: capitalize;">
                                    {{ $formattedDayTitle }}
                                </h3>
                                <span class="cierra-status-pill {{ $dayTotal > 0 ? 'confirmed' : 'pending_verification' }}">
                                    <span>{{ $dayTotal }} {{ $dayTotal === 1 ? 'Cita' : 'Citas' }}</span>
                                </span>
                            </div>
                            <span class="cierra-header-sub">Agenda diaria de citas y reservas en salón</span>
                        </div>
                    </div>
                    <button x-on:click="showModal = false" wire:click="closeDayModal" type="button" class="cierra-modal-close" title="Cerrar ventana">✕</button>
                </div>

                <!-- Resumen KPI del Día -->
                <div style="padding: 14px 22px 0 22px;">
                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; background: #f8fafc; padding: 12px; border-radius: 14px; border: 1px solid #e2e8f0;">
                        <div style="text-align: center;">
                            <div style="font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase;">Total Citas</div>
                            <div style="font-size: 16px; font-weight: 900; color: #0f172a; margin-top: 2px;">{{ $dayTotal }}</div>
                        </div>
                        <div style="text-align: center;">
                            <div style="font-size: 10px; font-weight: 700; color: #0d9488; text-transform: uppercase;">Confirmadas</div>
                            <div style="font-size: 16px; font-weight: 900; color: #0d9488; margin-top: 2px;">{{ $dayConfirmed }}</div>
                        </div>
                        <div style="text-align: center;">
                            <div style="font-size: 10px; font-weight: 700; color: #d97706; text-transform: uppercase;">Por Validar</div>
                            <div style="font-size: 16px; font-weight: 900; color: #d97706; margin-top: 2px;">{{ $dayPending }}</div>
                        </div>
                        <div style="text-align: center;">
                            <div style="font-size: 10px; font-weight: 700; color: #3b82f6; text-transform: uppercase;">Por Cobrar</div>
                            <div style="font-size: 13px; font-weight: 900; color: #1e3a5f; margin-top: 4px;">${{ number_format($dayBalance, 0, ',', '.') }}</div>
                        </div>
                    </div>
                </div>

                <!-- Lista de Citas del Día -->
                <div class="cierra-modal-body" style="max-height: 52vh; overflow-y: auto; padding: 16px 22px;">
                    @if($dayTotal === 0)
                        <!-- Empty State -->
                        <div style="text-align: center; padding: 36px 16px; background: #ffffff; border: 2px dashed #e2e8f0; border-radius: 16px;">
                            <div style="width: 52px; height: 52px; border-radius: 50%; background: #f0fdf9; color: #0d9488; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px auto;">
                                <svg style="width: 26px; height: 26px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/>
                                </svg>
                            </div>
                            <h4 style="font-size: 14px; font-weight: 800; color: #1e293b; margin: 0 0 4px 0;">No hay citas agendadas para este día</h4>
                            <p style="font-size: 12px; color: #64748b; margin: 0 0 16px 0;">Puedes agendar una nueva reserva o turno personalizado para esta fecha.</p>
                            <button x-on:click="showModal = false" wire:click="scheduleForDay('{{ $selectedDayDate }}')" type="button" class="btn-nueva-reserva" style="margin: 0 auto; display: inline-flex; width: auto; padding: 10px 20px;">
                                + Agendar Cita para este Día
                            </button>
                        </div>
                    @else
                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            @foreach($dayApts as $apt)
                                @php
                                    $status = $apt->status instanceof \App\Enums\AppointmentStatus ? $apt->status : \App\Enums\AppointmentStatus::tryFrom($apt->status);
                                    $statusClass = $status?->value ?? 'confirmed';
                                    $statusLabel = $status?->label() ?? 'Confirmada';
                                    $waUrl = $apt->client_phone ? 'https://wa.me/' . preg_replace('/[^0-9]/', '', $apt->client_phone) : null;
                                @endphp
                                <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px 16px; display: flex; flex-direction: column; gap: 10px; transition: all 0.15s ease; box-shadow: 0 2px 6px rgba(0,0,0,0.02);">
                                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                                        <!-- Horario y Servicio -->
                                        <div style="display: flex; align-items: center; gap: 10px;">
                                            <div style="background: #e6f7f2; color: #0d9488; font-weight: 900; font-size: 12px; padding: 6px 10px; border-radius: 8px; font-family: monospace;">
                                                {{ $apt->formatted_time_range }}
                                            </div>
                                            <div>
                                                <div style="font-weight: 800; font-size: 14px; color: #0f172a;">
                                                    {{ $apt->service?->name ?? 'Servicio' }}
                                                </div>
                                                <div style="font-size: 11px; color: #64748b;">
                                                    {{ $apt->service?->duration_minutes ?? 60 }} min &nbsp;•&nbsp; <span style="font-family: monospace; font-weight: 700; color: #0d9488;">#{{ $apt->appointment_number }}</span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Badge de Estado -->
                                        <span class="cierra-status-pill {{ $statusClass }}">
                                            <span style="width: 6px; height: 6px; border-radius: 50%; background: currentColor; display: inline-block;"></span>
                                            <span>{{ $statusLabel }}</span>
                                        </span>
                                    </div>

                                    <!-- Fila de Clienta y Finanzas -->
                                    <div style="display: flex; align-items: center; justify-content: space-between; border-top: 1px solid #f1f5f9; padding-top: 10px; flex-wrap: wrap; gap: 8px;">
                                        <!-- Info Clienta -->
                                        <div style="display: flex; align-items: center; gap: 8px;">
                                            <div style="width: 28px; height: 28px; border-radius: 50%; background: #f1f5f9; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 11px; color: #475569;">
                                                {{ substr($apt->client_name, 0, 1) }}
                                            </div>
                                            <div>
                                                <div style="font-weight: 700; font-size: 13px; color: #1e293b;">
                                                    {{ $apt->client_name }}
                                                </div>
                                                @if($apt->client_phone)
                                                    <div style="font-size: 11px; color: #64748b; display: flex; align-items: center; gap: 6px;">
                                                        <span>{{ $apt->client_phone }}</span>
                                                        @if($waUrl)
                                                            <a href="{{ $waUrl }}" target="_blank" title="Abrir chat de WhatsApp" 
                                                               style="display: inline-flex; align-items: center; gap: 2px; color: #16a34a; font-weight: 700; text-decoration: none; font-size: 10px; background: #dcfce7; padding: 2px 6px; border-radius: 6px;">
                                                                💬 WhatsApp
                                                            </a>
                                                        @endif
                                                    </div>
                                                @endif
                                            </div>
                                        </div>

                                        <!-- Liquidación + Botón Acción -->
                                        <div style="display: flex; align-items: center; gap: 14px;">
                                            <div style="text-align: right;">
                                                <div style="font-size: 10px; font-weight: 700; color: #64748b;">
                                                    Abono: <strong style="color: #0d9488;">${{ number_format($apt->deposit_paid ?: $apt->deposit_amount, 0, ',', '.') }}</strong>
                                                </div>
                                                <div style="font-size: 11px; font-weight: 800; color: #0f172a;">
                                                    Saldo: <strong style="color: #1e3a5f;">${{ number_format($apt->balance_due, 0, ',', '.') }}</strong>
                                                </div>
                                            </div>

                                            <button x-on:click="showModal = false" wire:click="selectAppointmentFromDayModal({{ $apt->id }})" 
                                                    type="button" 
                                                    style="background: #f0fdf9; color: #0d9488; border: 1px solid #a7f3d0; padding: 7px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; transition: all 0.15s ease;">
                                                Ver Detalle →
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <!-- Footer -->
                <div class="cierra-modal-footer">
                    <button x-on:click="showModal = false" wire:click="closeDayModal" type="button" class="cal-nav-btn" style="border: 1px solid #cbd5e1; background: white; font-size: 12px; padding: 8px 16px;">
                        Cerrar
                    </button>
                    
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button x-on:click="showModal = false" wire:click="switchToDayView('{{ $selectedDayDate }}')" 
                                type="button" 
                                style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 700; cursor: pointer;">
                            🕒 Ver Timeline Horario
                        </button>

                        <button x-on:click="showModal = false" wire:click="scheduleForDay('{{ $selectedDayDate }}')" 
                                type="button" 
                                class="btn-nueva-reserva" 
                                style="padding: 8px 16px; font-size: 12px; width: auto;">
                            + Nueva Cita en este Día
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Si la pantalla es móvil (< 768px) y la vista inicial es 'month', cambiar automáticamente a vista 'day'
            if (window.innerWidth < 768 && @js($viewMode === 'month')) {
                if (window.Livewire) {
                    const component = Livewire.find(document.querySelector('[wire\\:id]')?.getAttribute('wire:id'));
                    if (component) {
                        component.call('setViewMode', 'day');
                    }
                }
            }
        });
    </script>
</x-filament-panels::page>
