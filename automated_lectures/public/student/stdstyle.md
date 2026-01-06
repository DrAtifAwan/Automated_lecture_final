  <style>
    :root {
      --primary: #4361ee;
      --secondary: #3f37c9;
      --accent: #4cc9f0;
      --light: #f8f9fa;
      --dark: #212529;
      --success: #4bb543;
      --warning: #ff9e00;
      --info: #4895ef;
      --danger: #e63946;
    }
    
    body {
      background: linear-gradient(135deg, #f5f7fa 0%, #e4e8f0 100%);
      font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
      min-height: 100vh;
    }
    
    .navbar {
      background: white;
      box-shadow: 0 2px 15px rgba(0, 0, 0, 0.08);
      padding: 12px 0;
    }
    
    .navbar-brand {
      font-weight: 700;
      color: var(--primary) !important;
      font-size: 1.4rem;
    }
    
    .user-info {
      text-align: right;
    }
    
    .user-name {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 2px;
    }
    
    .user-email {
      color: #6c757d;
      font-size: 0.85rem;
    }
    
    .btn-logout {
      background: transparent;
      border: 1px solid #dee2e6;
      color: #6c757d;
      padding: 6px 12px;
      border-radius: 8px;
      transition: all 0.3s;
    }
    
    .btn-logout:hover {
      background: #f8f9fa;
      color: var(--primary);
    }
    
    .dashboard-container {
      padding: 30px 0;
    }
    
    .card {
      border: none;
      border-radius: 12px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
      transition: transform 0.3s, box-shadow 0.3s;
      margin-bottom: 20px;
    }
    
    .card:hover {
      transform: translateY(-5px);
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
    }
    
    .card-header {
      background: white;
      border-bottom: 1px solid #eef2f7;
      padding: 15px 20px;
      border-radius: 12px 12px 0 0 !important;
    }
    
    .card-title {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 0;
      font-size: 1.1rem;
    }
    
    .lecture-card {
      border-radius: 10px;
      border: 1px solid #eef2f7;
      padding: 15px;
      margin-bottom: 15px;
      transition: all 0.3s;
      background: white;
    }
    
    .lecture-card:hover {
      border-color: var(--primary);
      box-shadow: 0 5px 15px rgba(67, 97, 238, 0.1);
    }
    
    .lecture-card.conflict {
      border-left: 4px solid var(--danger);
      background: rgba(230, 57, 70, 0.02);
    }
    
    .lecture-code {
      font-weight: 700;
      color: var(--primary);
      font-family: monospace;
      font-size: 1.1rem;
    }
    
    .lecture-title {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 5px;
    }
    
    .lecture-details {
      color: #6c757d;
      font-size: 0.9rem;
      margin-bottom: 5px;
    }
    
    .lecture-time {
      display: inline-block;
      background: rgba(67, 97, 238, 0.1);
      color: var(--primary);
      padding: 4px 10px;
      border-radius: 6px;
      font-size: 0.85rem;
      font-weight: 500;
    }
    
    .lecture-room {
      display: inline-block;
      background: rgba(76, 201, 240, 0.1);
      color: var(--info);
      padding: 4px 10px;
      border-radius: 6px;
      font-size: 0.85rem;
      font-weight: 500;
      margin-left: 5px;
    }
    
    .lecture-faculty {
      color: #6c757d;
      font-size: 0.9rem;
    }
    
    .btn-details {
      background: var(--primary);
      color: white;
      border: none;
      padding: 6px 12px;
      border-radius: 6px;
      font-size: 0.85rem;
      transition: all 0.3s;
    }
    
    .btn-details:hover {
      background: var(--secondary);
      color: white;
    }
    
    .btn-view-toggle {
      background: transparent;
      border: 1px solid #dee2e6;
      color: #6c757d;
      padding: 6px 12px;
      border-radius: 6px;
      font-size: 0.85rem;
      transition: all 0.3s;
    }
    
    .btn-view-toggle.active {
      background: var(--primary);
      color: white;
      border-color: var(--primary);
    }
    
    .filter-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .form-control-sm {
      border-radius: 8px;
      border: 1px solid #e9ecef;
      padding: 8px 12px;
    }
    
    .form-control-sm:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.15);
    }
    
    .table-card {
      background: white;
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .table thead th {
      background: #f8f9fa;
      border-bottom: 2px solid #e9ecef;
      font-weight: 600;
      color: var(--dark);
      padding: 12px 15px;
    }
    
    .table tbody td {
      padding: 12px 15px;
      vertical-align: middle;
      border-color: #f1f3f9;
    }
    
    .timeslot-header {
      background: #f8f9fa;
      font-weight: 600;
      color: var(--dark);
    }
    
    .cell-entry {
      display: block;
      padding: 10px;
      border-radius: 8px;
      background: white;
      margin: 5px 0;
      font-size: 0.9rem;
      box-shadow: 0 2px 5px rgba(0, 0, 0, 0.05);
      text-decoration: none;
      color: inherit;
      border: 1px solid #f1f3f9;
      transition: all 0.3s;
    }
    
    .cell-entry:hover {
      background: #f8f9fa;
      text-decoration: none;
      color: inherit;
      border-color: var(--primary);
    }
    
    .cell-entry.conflict {
      border: 2px solid var(--danger);
      background: rgba(230, 57, 70, 0.05);
    }
    
    .empty-cell {
      color: #adb5bd;
      font-size: 0.9rem;
      text-align: center;
      padding: 10px;
    }
    
    .profile-card {
      background: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
      color: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 10px 30px rgba(67, 97, 238, 0.3);
    }
    
    .profile-name {
      font-weight: 700;
      font-size: 1.2rem;
      margin-bottom: 5px;
    }
    
    .profile-email {
      opacity: 0.9;
      font-size: 0.9rem;
      margin-bottom: 15px;
    }
    
    .profile-details {
      display: flex;
      justify-content: space-between;
      margin-top: 15px;
    }
    
    .profile-item {
      text-align: center;
    }
    
    .profile-label {
      font-size: 0.8rem;
      opacity: 0.8;
    }
    
    .profile-value {
      font-weight: 600;
      font-size: 1rem;
    }
    
    .btn-profile {
      background: rgba(255, 255, 255, 0.2);
      color: white;
      border: 1px solid rgba(255, 255, 255, 0.3);
      border-radius: 6px;
      padding: 6px 12px;
      font-size: 0.85rem;
      transition: all 0.3s;
    }
    
    .btn-profile:hover {
      background: white;
      color: var(--primary);
    }
    
    .messages-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .message-item {
      padding: 12px 0;
      border-bottom: 1px solid #f1f3f9;
      transition: background 0.2s;
    }
    
    .message-item:hover {
      background: #f8f9fa;
    }
    
    .message-item:last-child {
      border-bottom: none;
    }
    
    .message-subject {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 5px;
    }
    
    .message-preview {
      color: #6c757d;
      font-size: 0.9rem;
    }
    
    .badge-unread {
      background: var(--primary);
      color: white;
      border-radius: 50%;
      width: 20px;
      height: 20px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 0.7rem;
      margin-left: 5px;
    }
    
    .quick-links-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .btn-quick-link {
      background: transparent;
      border: 1px solid #dee2e6;
      color: #6c757d;
      padding: 8px 15px;
      border-radius: 8px;
      font-size: 0.85rem;
      transition: all 0.3s;
      margin-bottom: 10px;
      width: 100%;
      text-align: left;
    }
    
    .btn-quick-link:hover {
      background: #f8f9fa;
      color: var(--primary);
      border-color: var(--primary);
    }
    
    .export-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .btn-export {
      background: transparent;
      border: 1px solid #dee2e6;
      color: #6c757d;
      padding: 8px 15px;
      border-radius: 8px;
      font-size: 0.85rem;
      transition: all 0.3s;
      margin-bottom: 10px;
      width: 100%;
      text-align: left;
    }
    
    .btn-export:hover {
      background: #f8f9fa;
      color: var(--primary);
      border-color: var(--primary);
    }
    
    .stats-card {
      background: white;
      border-radius: 12px;
      padding: 15px;
      text-align: center;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
    }
    
    .stats-number {
      font-size: 1.5rem;
      font-weight: 700;
      color: var(--primary);
    }
    
    .stats-label {
      color: #6c757d;
      font-size: 0.9rem;
    }
    
    .no-data {
      text-align: center;
      padding: 40px 20px;
      color: #6c757d;
    }
    
    .no-data i {
      font-size: 3rem;
      margin-bottom: 15px;
      opacity: 0.5;
    }
    
    .mono {
      font-family: monospace;
    }
    
    @media (max-width: 768px) {
      .user-info {
        text-align: left;
        margin-bottom: 15px;
      }
      
      .profile-details {
        flex-direction: column;
        gap: 10px;
      }
      
      .profile-item {
        text-align: left;
        display: flex;
        justify-content: space-between;
      }
    }
    
    @media print {
      .no-print {
        display: none !important;
      }
      
      body {
        background: white !important;
      }
      
      .card {
        box-shadow: none !important;
        border: 1px solid #dee2e6 !important;
      }
    }
  </style>