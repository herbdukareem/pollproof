<?php

namespace App\Enums;

/**
 * Features added from the integration plan. Each is off for a campaign until the DG turns it on
 * under Admin, Campaign, so a deploy never changes what a campaign sees or counts by itself.
 */
enum Feature: string
{
    case UnitSteps = 'unit_steps';
    case SheetPhotos = 'sheet_photos';
    case FormChecks = 'form_checks';
    case HeldFilings = 'held_filings';
    case SupervisorFiling = 'supervisor_filing';
    case DeskResults = 'desk_results';
    case LgaDesks = 'lga_desks';
    case AlertClaims = 'alert_claims';
    case AssignedTasks = 'assigned_tasks';
    case CodeSignIn = 'code_sign_in';
    case NetworkCoverage = 'network_coverage';
    case IdleSignOut = 'idle_sign_out';
    case CrashReports = 'crash_reports';
    case IncidentEscalation = 'incident_escalation';

    public function label(): string
    {
        return match ($this) {
            self::UnitSteps => 'Polling-unit status taps',
            self::SheetPhotos => 'Sheet photos for every ballot',
            self::FormChecks => 'Checks on the form figures',
            self::HeldFilings => 'Hold a second filing for a unit',
            self::SupervisorFiling => 'Ward supervisors file for any unit',
            self::DeskResults => 'Results taken down by phone',
            self::LgaDesks => 'Desks by LGA',
            self::AlertClaims => 'Alerts claimed with "I have this"',
            self::AssignedTasks => 'Incidents sent to an agent to check',
            self::CodeSignIn => 'Sign-in by code or QR slip',
            self::NetworkCoverage => 'Network coverage by unit',
            self::IdleSignOut => 'Sign out when left idle',
            self::CrashReports => 'Crash reports from phones',
            self::IncidentEscalation => 'Escalate incidents to the incident manager',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::UnitSteps => 'Agents tap each step from arriving to the EC8A being pasted. A No lists the unit under Problems on the ground.',
            self::SheetPhotos => 'Agents photograph the result sheet of every ballot. Photos never count as results, and a retake keeps the first photo.',
            self::FormChecks => 'Registered voters and the written totals are typed from the EC8A and checked. Flagged results wait in Verify results.',
            self::HeldFilings => 'A second filing for a unit by someone else is held out of every total until a verifier decides.',
            self::SupervisorFiling => 'Ward supervisors can send the result for any unit in their ward (agent app 2.0).',
            self::DeskResults => 'Staff type a result an agent reads out over the phone. It is marked as filed on their behalf.',
            self::LgaDesks => 'Call-centre staff work only the LGAs given to them.',
            self::AlertClaims => 'Staff claim an alert so others know it is in hand. Unclaimed urgent alerts escalate after 5 minutes.',
            self::AssignedTasks => 'An incident can be sent to an agent with an instruction, and they report back (agent app 2.0).',
            self::CodeSignIn => 'Agents sign in with a six-digit code or its QR slip, and again later with no signal (agent app 2.0).',
            self::NetworkCoverage => 'Units are marked as having no, weak or good network, and readiness flags agents who must sign in before travelling.',
            self::IdleSignOut => 'The agent app signs out after 2 hours untouched and the dashboard after 30 minutes.',
            self::CrashReports => 'The agent app reports crashes when it has signal.',
            self::IncidentEscalation => 'Escalating an incident asks why and what was tried, then notifies the LGA\'s incident manager in the app; closing it sends them a stand-down.',
        };
    }

    /** Whether the feature needs agent app 2.0 to be any use. */
    public function needsNewApp(): bool
    {
        return in_array($this, [self::UnitSteps, self::SheetPhotos, self::SupervisorFiling, self::AssignedTasks, self::CodeSignIn, self::CrashReports], true);
    }
}
