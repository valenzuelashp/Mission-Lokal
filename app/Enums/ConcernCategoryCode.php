<?php

namespace App\Enums;

enum ConcernCategoryCode: string
{
    case Traffic = 'TRAFFIC';
    case Waste = 'WASTE';
    case Noise = 'NOISE';
    case Vawc = 'VAWC';
    case Infrastructure = 'INFRA';
    case Drainage = 'DRAINAGE';
    case Animals = 'ANIMALS';
    case Property = 'PROPERTY';
    case Other = 'OTHER';

    public function label(): string
    {
        return match ($this) {
            self::Traffic => 'Traffic and parking',
            self::Waste => 'Garbage and illegal dumping',
            self::Noise => 'Noise or neighborhood disturbance',
            self::Vawc => 'Domestic abuse and family safety',
            self::Infrastructure => 'Road, streetlight, and utility problems',
            self::Drainage => 'Flooding and blocked drains',
            self::Animals => 'Stray animals and animal bites',
            self::Property => 'Barangay buildings and equipment',
            self::Other => 'Other community concern',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Traffic => 'Illegal parking, blocked roads, unsafe driving, or traffic problems',
            self::Waste => 'Missed garbage collection, illegal dumping, or sanitation problems',
            self::Noise => 'Loud noise, karaoke, public disturbance, or neighborhood disputes',
            self::Vawc => 'Domestic abuse, violence against women and children, or family altercations',
            self::Infrastructure => 'Potholes, damaged sidewalks or streetlights, exposed wires, or water and power problems',
            self::Drainage => 'Street flooding, blocked canals or drains, or overflowing manholes',
            self::Animals => 'Stray or injured animals, aggressive animals, or animal bites',
            self::Property => 'Repairs needed at barangay buildings, parks, halls, or equipment',
            self::Other => 'A community concern that does not fit another category',
        };
    }

    public function department(): ?PersonnelDepartment
    {
        return match ($this) {
            self::Traffic => PersonnelDepartment::TrafficManagement,
            self::Waste => PersonnelDepartment::Environmental,
            self::Noise, self::Vawc => PersonnelDepartment::PeaceOrder,
            self::Infrastructure, self::Drainage => PersonnelDepartment::UtilityInfrastructure,
            self::Animals => PersonnelDepartment::TamboAnimalResponse,
            self::Property => PersonnelDepartment::Maintenance,
            self::Other => null,
        };
    }

    public function roles(): array
    {
        return match ($this) {
            self::Traffic => ['traffic_control'],
            self::Waste => ['sanitation'],
            self::Noise => ['tanod', 'lupon'],
            self::Vawc => ['vaw_desk', 'lupon'],
            self::Infrastructure, self::Drainage => ['public_works'],
            self::Animals => ['animal_response'],
            self::Property => ['maintenance'],
            self::Other => ['admin'],
        };
    }

    public function routing(): array
    {
        return ['routed_department' => $this->department()?->value ?? 'admin_triage', 'routed_roles' => $this->roles()];
    }

    public static function options(): array
    {
        return array_map(fn (self $category) => [
            'value' => strtolower($category->value), 'label' => $category->label(),
            'description' => $category->description(), 'force_private' => $category === self::Vawc,
        ], self::cases());
    }
}
