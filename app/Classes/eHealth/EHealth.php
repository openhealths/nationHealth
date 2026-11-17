<?php

declare(strict_types=1);

namespace App\Classes\eHealth;

use App\Classes\eHealth\Api\Address;
use App\Classes\eHealth\Api\Approval;
use App\Classes\eHealth\Api\Auth;
use App\Classes\eHealth\Api\CarePlan;
use App\Classes\eHealth\Api\CarePlanActivity;
use App\Classes\eHealth\Api\Configuration;
use App\Classes\eHealth\Api\Connection;
use App\Classes\eHealth\Api\Contract;
use App\Classes\eHealth\Api\ContractRequest;
use App\Classes\eHealth\Api\Declaration;
use App\Classes\eHealth\Api\DeclarationRequest;
use App\Classes\eHealth\Api\DeviceDefinition;
use App\Classes\eHealth\Api\DiagnoseGroup;
use App\Classes\eHealth\Api\Dictionary;
use App\Classes\eHealth\Api\Division;
use App\Classes\eHealth\Api\Drug;
use App\Classes\eHealth\Api\Employee;
use App\Classes\eHealth\Api\EmployeeRequest;
use App\Classes\eHealth\Api\EmployeeRole;
use App\Classes\eHealth\Api\Equipment;
use App\Classes\eHealth\Api\ForbiddenGroup;
use App\Classes\eHealth\Api\HealthcareService;
use App\Classes\eHealth\Api\Job;
use App\Classes\eHealth\Api\LegalEntity;
use App\Classes\eHealth\Api\License;
use App\Classes\eHealth\Api\MedicalProgram;
use App\Classes\eHealth\Api\MergeRequest;
use App\Classes\eHealth\Api\Party;
use App\Classes\eHealth\Api\Patient;
use App\Classes\eHealth\Api\Patient\ClinicalImpression;
use App\Classes\eHealth\Api\Patient\Composition;
use App\Classes\eHealth\Api\Patient\Condition;
use App\Classes\eHealth\Api\Patient\DetectedIssue;
use App\Classes\eHealth\Api\Patient\Device;
use App\Classes\eHealth\Api\Patient\DeviceAssociation;
use App\Classes\eHealth\Api\Patient\DeviceDispense;
use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Classes\eHealth\Api\Patient\DiagnosticReport;
use App\Classes\eHealth\Api\Patient\Encounter;
use App\Classes\eHealth\Api\Patient\Episode;
use App\Classes\eHealth\Api\Patient\Immunization;
use App\Classes\eHealth\Api\Patient\MedicationDispense;
use App\Classes\eHealth\Api\Patient\MedicationRequest;
use App\Classes\eHealth\Api\Patient\Observation;
use App\Classes\eHealth\Api\Patient\Procedure;
use App\Classes\eHealth\Api\Patient\ServiceRequest;
use App\Classes\eHealth\Api\Patient\Specimen;
use App\Classes\eHealth\Api\Person;
use App\Classes\eHealth\Api\PersonMarker;
use App\Classes\eHealth\Api\PersonRequest;
use App\Classes\eHealth\Api\Preperson;
use App\Classes\eHealth\Api\RuleEngineRules;
use App\Classes\eHealth\Api\Service;
use App\Classes\eHealth\Api\Verification;
use App\Classes\eHealth\Api\Connection;
use App\Classes\eHealth\Api\Patient\MedicationRequest;
use App\Classes\eHealth\Api\Patient\MedicationDispense;
use App\Classes\eHealth\Api\Patient\ServiceRequest;
use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Classes\eHealth\Errors\ErrorHandler;
use App\Contracts\ApiErrorTranslator;

final class EHealth
{
    /**
     * Resolve the shared error handler with the resource's translator when supplied,
     * so each API resource can use its own translations for eHealth errors.
     * The handler uses the base translator by default.
     */
    public static function errorHandler(?ApiErrorTranslator $errorTranslator = null): ErrorHandler
    {
        return app(ErrorHandler::class, $errorTranslator !== null ? ['errorTranslator' => $errorTranslator] : []);
    }

    public static function approval(): Approval
    {
        return app(Approval::class);
    }

    public static function license(): License
    {
        return app(License::class);
    }

    public static function job(): Job
    {
        return app(Job::class);
    }

    public static function configuration(): Configuration
    {
        return app(Configuration::class);
    }

    public static function deviceDefinition(): DeviceDefinition
    {
        return app(DeviceDefinition::class);
    }

    public static function preperson(): Preperson
    {
        return app(Preperson::class);
    }

    public static function mergeRequest(): MergeRequest
    {
        return app(MergeRequest::class);
    }

    public static function personRequest(): PersonRequest
    {
        return app(PersonRequest::class);
    }

    public static function person(): Person
    {
        return app(Person::class);
    }

    public static function personMarker(): PersonMarker
    {
        return app(PersonMarker::class);
    }

    public static function patient(): Patient
    {
        return app(Patient::class);
    }

    public static function declarationRequest(): DeclarationRequest
    {
        return app(DeclarationRequest::class);
    }

    public static function declaration(): Declaration
    {
        return app(Declaration::class);
    }

    public static function ruleEngineRules(): RuleEngineRules
    {
        return app(RuleEngineRules::class);
    }

    public static function division(): Division
    {
        return app(Division::class);
    }

    public static function healthcareService(): HealthcareService
    {
        return app(HealthcareService::class);
    }

    public static function employee(): Employee
    {
        return app(Employee::class);
    }

    public static function employeeRequest(): EmployeeRequest
    {
        return app(EmployeeRequest::class);
    }

    public static function employeeRole(): EmployeeRole
    {
        return app(EmployeeRole::class);
    }

    public static function equipment(): Equipment
    {
        return app(Equipment::class);
    }

    public static function party(): Party
    {
        return app(Party::class);
    }

    public static function legalEntity(): LegalEntity
    {
        return app(LegalEntity::class);
    }

    public static function contractRequest(): ContractRequest
    {
        return app(ContractRequest::class);
    }

    public static function contract(): Contract
    {
        return app(Contract::class);
    }

    public static function auth(): Auth
    {
        return app(Auth::class);
    }

    public static function medicalProgram(): MedicalProgram
    {
        return app(MedicalProgram::class);
    }

    public static function address(): Address
    {
        return app(Address::class);
    }

    public static function dictionary(): Dictionary
    {
        return app(Dictionary::class);
    }

    public static function service(): Service
    {
        return app(Service::class);
    }

    public static function carePlan(): CarePlan
    {
        return app(CarePlan::class);
    }

    public static function carePlanActivity(): CarePlanActivity
    {
        return app(CarePlanActivity::class);
    }

    public static function verification(): Verification
    {
        return app(Verification::class);
    }

    public static function drug(): Drug
    {
        return app(Drug::class);
    }

    public static function diagnoseGroup(): DiagnoseGroup
    {
        return app(DiagnoseGroup::class);
    }

    public static function forbiddenGroup(): ForbiddenGroup
    {
        return app(ForbiddenGroup::class);
    }

    // Medical Events
    public static function episode(): Episode
    {
        return app(Episode::class);
    }

    public static function encounter(): Encounter
    {
        return app(Encounter::class);
    }

    public static function clinicalImpression(): ClinicalImpression
    {
        return app(ClinicalImpression::class);
    }

    public static function composition(): Composition
    {
        return app(Composition::class);
    }

    public static function immunization(): Immunization
    {
        return app(Immunization::class);
    }

    public static function procedure(): Procedure
    {
        return app(Procedure::class);
    }

    public static function condition(): Condition
    {
        return app(Condition::class);
    }

    public static function observation(): Observation
    {
        return app(Observation::class);
    }

    public static function diagnosticReport(): DiagnosticReport
    {
        return app(DiagnosticReport::class);
    }

    public static function connection(): Connection
    {
        return app(Connection::class);
    }

    public static function medicationRequest(): MedicationRequest
    {
        return app(MedicationRequest::class);
    }

    public static function medicationRequestRequest(): Patient\MedicationRequestRequest
    {
        return app(Patient\MedicationRequestRequest::class);
    }

    public static function medicationDispense(): MedicationDispense
    {
        return app(MedicationDispense::class);
    }

    public static function serviceRequest(): ServiceRequest
    {
        return app(ServiceRequest::class);
    }

    public static function deviceRequest(): DeviceRequest
    {
        return app(DeviceRequest::class);
    }

    public static function device(): Device
    {
        return app(Device::class);
    }

    public static function deviceDispense(): DeviceDispense
    {
        return app(DeviceDispense::class);
    }

    public static function detectedIssue(): DetectedIssue
    {
        return app(DetectedIssue::class);
    }

    public static function deviceAssociation(): DeviceAssociation
    {
        return app(DeviceAssociation::class);
    }

    public static function specimen(): Specimen
    {
        return app(Specimen::class);
    }
}
