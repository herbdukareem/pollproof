<?php

namespace App\Enums;

enum Role: string
{
    case Dg = 'dg';
    case SituationRoom = 'situation_room';
    case Verifier = 'verifier';
    case DataOfficer = 'data_officer';
    case Legal = 'legal';
    case Finance = 'finance';
    case LgaSupervisor = 'lga_supervisor';
    case WardSupervisor = 'ward_supervisor';
    case Agent = 'agent';
    case CollationAgent = 'collation_agent';
    case CallCentre = 'call_centre';
    case CallCentreSupervisor = 'call_centre_supervisor';
    case Display = 'display';

    /** Roles that sign in to the mobile app with a phone OTP. */
    public function label(): string
    {
        return match ($this) {
            self::Dg => 'Director-General',
            self::SituationRoom => 'Situation Room',
            self::Verifier => 'Results Verifier',
            self::DataOfficer => 'Data Officer',
            self::Legal => 'Legal Team',
            self::Finance => 'Finance Officer',
            self::LgaSupervisor => 'LGA Supervisor',
            self::WardSupervisor => 'Ward Supervisor',
            self::Agent => 'Polling Unit Agent',
            self::CollationAgent => 'Collation Agent',
            self::CallCentre => 'Call Centre',
            self::CallCentreSupervisor => 'Call Centre Supervisor',
            self::Display => 'Wall Display',
        };
    }

    public function isField(): bool
    {
        return in_array($this, [self::Agent, self::CollationAgent, self::WardSupervisor, self::LgaSupervisor], true);
    }

    /** Command-room roles that work only the LGAs given to them, once desks by LGA are on. */
    public function isDesk(): bool
    {
        return $this === self::CallCentre;
    }

    /** Roles allowed to see agent phone numbers. */
    public function canSeePhones(): bool
    {
        return in_array($this, [self::Dg, self::SituationRoom, self::LgaSupervisor, self::WardSupervisor, self::CallCentre, self::CallCentreSupervisor], true);
    }
}
