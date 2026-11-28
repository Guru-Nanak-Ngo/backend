<?php

namespace App\Enums;

enum AuditEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case ForceDeleted = 'force_deleted';
    case Viewed = 'viewed';
    case Login = 'login';
    case LoginFailed = 'login_failed';
    case Logout = 'logout';
    case PasswordChanged = 'password_changed';
    case StatusChanged = 'status_changed';
    case RolesChanged = 'roles_changed';
    case PermissionsChanged = 'permissions_changed';
    case SettingsChanged = 'settings_changed';
}
