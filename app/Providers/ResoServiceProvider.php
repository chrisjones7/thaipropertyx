<?php

namespace App\Providers;

use App\Http\Middleware\RestrictResoGrant;
use App\Models\Agency;
use App\Models\Property;
use App\Models\PropertyMedia;
use App\Models\User;
use App\Services\Reso\PropertyEntitySet;
use App\Services\Reso\MediaEntitySet;
use App\Services\Reso\OfficeEntitySet;
use App\Services\Reso\MemberEntitySet;
use App\Services\Reso\LookupEntitySet;
use App\Services\Reso\ResoClientRepository;
use DateInterval;
use Flat3\Lodata\Facades\Lodata;
use Flat3\Lodata\Annotation\Capabilities\V1 as Capabilities;
use Flat3\Lodata\Type;
use Flat3\Lodata\Annotation;
use Flat3\Lodata\Type\String_;
use Flat3\Lodata\DeclaredProperty;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\EntitySet;
use Flat3\Lodata\Type\Boolean;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Passport;

class ResoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();

        $this->app->bind(
            ClientRepository::class,
            ResoClientRepository::class
        );
    }

    public function boot(): void
    {
        Passport::clientCredentialsTokensExpireIn(
            new DateInterval('PT1H')
        );

        Passport::tokensCan([
            'reso:read' => 'Read authorized RESO resources',
        ]);

        Route::post(
            '/oauth/token',
            [AccessTokenController::class, 'issueToken']
        )->middleware([
            'throttle:60,1',
            RestrictResoGrant::class,
        ])->name('passport.token');

        $this->app->booted(function (): void {
            $this->configureResoCapabilities();

            $propertySet = $this->registerPropertyResource();

            $this->registerMediaResource();
            $this->registerOfficeResource();
            $this->registerMemberResource();
            $this->registerLookupResource();

            // Register Property-to-Media navigation
            // after the resources have been registered.
            $propertySet->discoverRelationship(
    'images',
    'Media',
    'Photographs associated with the property'
);

$propertySet->discoverRelationship(
    'agency',
    'ListOffice',
    'Office responsible for the property listing'
);

$propertySet->discoverRelationship(
    'assignedUser',
    'ListAgent',
    'Authorised agent assigned to the property listing'
);
        });
    }

    protected function registerPropertyResource(): PropertyEntitySet
    {
        $type = new EntityType(
            'Property',
            'com.thaipropertyx.reso'
        );

        $type->setKey(
            new DeclaredProperty('ListingKey', Type::string())
        );

        $fields = [
            // Listing identification and status.
            'ListingId' => Type::string(),
            'StandardStatus' => Type::string(),

// Listing office and authorised agent.
'ListOfficeKey' => Type::string(),
'ListAgentKey' => Type::string(),

            // Standard RESO property classifications.
            'PropertyType' => Type::string(),
            'PropertySubType' => Type::string(),

            // Original TPX property classification.
            'TPXPropertyType' => Type::string(),

            // Standard RESO pricing.
            'ListPrice' => Type::decimal(),
            'LeaseConsideredYN' => Type::boolean(),

            // TPX pricing and transaction extensions.
            'TPXSalePrice' => Type::decimal(),
            'TPXRentalPrice' => Type::decimal(),
            'TPXRentalFrequency' => Type::string(),
            'TPXCurrency' => Type::string(),
            'ForSale' => Type::boolean(),
            'ForRent' => Type::boolean(),

            // Property details.
            'BedroomsTotal' => Type::int64(),
            'BathroomsTotalInteger' => Type::int64(),
            'YearBuilt' => Type::int64(),
            'LivingArea' => Type::decimal(),
            'LotSizeArea' => Type::decimal(),
            'LivingAreaUnits' => Type::string(),
            'LotSizeUnits' => Type::string(),
            'ParkingTotal' => Type::decimal(),
            'Furnished' => Type::string(),

            // Property address.
            'StreetAddress' => Type::string(),
            'UnparsedAddress' => Type::string(),
            'City' => Type::string(),
            'SubdivisionName' => Type::string(),
            'StateOrProvince' => Type::string(),
            'PostalCode' => Type::string(),
            'Country' => Type::string(),

            // Geographic coordinates.
            'Latitude' => Type::decimal(),
            'Longitude' => Type::decimal(),

            // Description and modification timestamp.
            'PublicRemarks' => Type::string(),
            'ModificationTimestamp' => Type::datetimeoffset(),
        ];

        $lookupNames = [
                'StandardStatus' => 'StandardStatus',
                'PropertyType' => 'PropertyType',
                'PropertySubType' => 'PropertySubType',
                'LivingAreaUnits' => 'LivingAreaUnits',
                'LotSizeUnits' => 'LotSizeUnits',
                'Furnished' => 'Furnished',
                'City' => 'City',
                'StateOrProvince' => 'StateOrProvince',
                'Country' => 'Country',
        ];

        foreach ($fields as $name => $fieldType) {
            $property = new DeclaredProperty($name, $fieldType);
            if (isset($lookupNames[$name])) {
                $annotation = new Annotation();
                $annotation->setIdentifier('RESO.OData.Metadata.LookupName');
                $annotation->setValue(new String_($lookupNames[$name]));
                $property->addAnnotation($annotation);
            }
            $type->addProperty($property);
        }

        $entitySet = new PropertyEntitySet(
            Property::class,
            $type
        );

        // Explicit RESO resource identifier.
        $entitySet->setIdentifier('Property');

        $this->configureReadOnlyResource($entitySet);

        Lodata::add($entitySet, 'Property');

        return $entitySet;
    }

    protected function registerMediaResource(): MediaEntitySet
    {
        $type = new EntityType(
            'Media',
            'com.thaipropertyx.reso'
        );

        $type->setKey(
            new DeclaredProperty('MediaKey', Type::string())
        );

        $fields = [
            // Media identification.
            'ResourceRecordKey' => Type::string(),
            'ResourceName' => Type::string(),

            // Media classification and URL.
            'MediaCategory' => Type::string(),
            'MediaURL' => Type::string(),

            // Display order and preferred photograph.
            'Order' => Type::int64(),
            'PreferredPhotoYN' => Type::boolean(),

            // Media descriptions.
            'ShortDescription' => Type::string(),
            'LongDescription' => Type::string(),

            // Image dimensions.
            'ImageWidth' => Type::int64(),
            'ImageHeight' => Type::int64(),

            // TPX media extensions.
            'TPXThumbnailURL' => Type::string(),
            'TPXMediaType' => Type::string(),
            'TPXMimeType' => Type::string(),
            'TPXFileSize' => Type::int64(),

            // Modification timestamp.
            'ModificationTimestamp' => Type::datetimeoffset(),
        ];

        $lookupNames = [
                'ResourceName' => 'ResourceName',
                'MediaCategory' => 'MediaCategory',
        ];

        foreach ($fields as $name => $fieldType) {
            $property = new DeclaredProperty($name, $fieldType);
            if (isset($lookupNames[$name])) {
                $annotation = new Annotation();
                $annotation->setIdentifier('RESO.OData.Metadata.LookupName');
                $annotation->setValue(new String_($lookupNames[$name]));
                $property->addAnnotation($annotation);
            }
            $type->addProperty($property);
        }

        $entitySet = new MediaEntitySet(
            PropertyMedia::class,
            $type
        );

        // Explicit RESO resource identifier.
        $entitySet->setIdentifier('Media');

        $this->configureReadOnlyResource($entitySet);

        Lodata::add($entitySet, 'Media');

        return $entitySet;
    }

    protected function registerOfficeResource(): OfficeEntitySet
    {
        $type = new EntityType(
            'Office',
            'com.thaipropertyx.reso'
        );

        $type->setKey(
            new DeclaredProperty('OfficeKey', Type::string())
        );

        $fields = [
            // Office identification.
            'OfficeName' => Type::string(),

            // Office contact information.
            'OfficeEmail' => Type::string(),
            'OfficePhone' => Type::string(),
            'OfficeURL' => Type::string(),

            // Office address.
            'OfficeAddress1' => Type::string(),
            'OfficeAddress2' => Type::string(),
            'OfficeCity' => Type::string(),
            'OfficeStateOrProvince' => Type::string(),
            'OfficePostalCode' => Type::string(),
            'OfficeCountry' => Type::string(),

            // Modification timestamp.
            'ModificationTimestamp' => Type::datetimeoffset(),
        ];

        $lookupNames = [
                'OfficeStateOrProvince' => 'StateOrProvince',
                'OfficeCountry' => 'Country',
        ];

        foreach ($fields as $name => $fieldType) {
            $property = new DeclaredProperty($name, $fieldType);
            if (isset($lookupNames[$name])) {
                $annotation = new Annotation();
                $annotation->setIdentifier('RESO.OData.Metadata.LookupName');
                $annotation->setValue(new String_($lookupNames[$name]));
                $property->addAnnotation($annotation);
            }
            $type->addProperty($property);
        }

        $entitySet = new OfficeEntitySet(
            Agency::class,
            $type
        );

        // Explicit RESO resource identifier.
        $entitySet->setIdentifier('Office');

        $this->configureReadOnlyResource($entitySet);

        Lodata::add($entitySet, 'Office');

        return $entitySet;
    }

    protected function registerMemberResource(): MemberEntitySet
    {
        $type = new EntityType(
            'Member',
            'com.thaipropertyx.reso'
        );

        $type->setKey(
            new DeclaredProperty('MemberKey', Type::string())
        );

        $fields = [
            // Member and office identification.
            'OfficeKey' => Type::string(),
            'MemberFullName' => Type::string(),

            // Member contact information.
            'MemberEmail' => Type::string(),
            'MemberDirectPhone' => Type::string(),

            // Modification timestamp.
            'ModificationTimestamp' => Type::datetimeoffset(),
        ];

        foreach ($fields as $name => $fieldType) {
            $type->addDeclaredProperty($name, $fieldType);
        }

        $entitySet = new MemberEntitySet(
            User::class,
            $type
        );

        // Explicit RESO resource identifier.
        $entitySet->setIdentifier('Member');

        $this->configureReadOnlyResource($entitySet);

        Lodata::add($entitySet, 'Member');

        return $entitySet;
    }

    protected function registerLookupResource(): LookupEntitySet
    {
        $type = new EntityType(
            'Lookup',
            'com.thaipropertyx.reso'
        );

        $type->setKey(
            new DeclaredProperty('LookupKey', Type::string())
        );

        $fields = [
            // Lookup classification and value.
            'LookupName' => Type::string(),
            'LookupValue' => Type::string(),
            'ModificationTimestamp' => Type::datetimeoffset(),
        ];

        foreach ($fields as $name => $fieldType) {
            $type->addDeclaredProperty($name, $fieldType);
        }

        $entitySet = new LookupEntitySet(
            'Lookup',
            $type
        );

        // Explicit RESO resource identifier.
        $entitySet->setIdentifier('Lookup');

        $this->configureReadOnlyResource($entitySet);

        Lodata::add($entitySet, 'Lookup');

        return $entitySet;
    }

    protected function configureReadOnlyResource(EntitySet $entitySet): void
    {
        $annotations = $entitySet->getAnnotations();

        $annotations->firstByClass(Capabilities\SearchRestrictions::class)
            ?->setSearchable(false);

        $annotations->firstByClass(Capabilities\InsertRestrictions::class)
            ?->setInsertable(false);

        $annotations->firstByClass(Capabilities\UpdateRestrictions::class)
            ?->setUpdatable(false)
            ->setDeltaUpdateSupported(false);

        $annotations->firstByClass(Capabilities\DeleteRestrictions::class)
            ?->setDeletable(false);

        $annotations->firstByClass(Capabilities\DeepInsertSupport::class)
            ?->setSupported(false)
            ->setContentIDSupported(false);
    }

    protected function configureResoCapabilities(): void
    {
        $annotations = Lodata::getAnnotations();

        $disabledCapabilities = [
            Capabilities\AsynchronousRequestsSupported::class,
            Capabilities\BatchSupported::class,
            Capabilities\QuerySegmentSupported::class,
        ];

        foreach ($disabledCapabilities as $capability) {
            $annotation = $annotations->firstByClass($capability);

            if ($annotation !== null) {
                $annotation->setValue(new Boolean(false));
            }
        }

        $removedCapabilities = [
            Capabilities\BatchSupport::class,
            Capabilities\CallbackSupported::class,
            Capabilities\ConformanceLevel::class,
        ];

        foreach ($removedCapabilities as $capability) {
            $annotation = $annotations->firstByClass($capability);

            if ($annotation !== null) {
                $annotations->drop($annotation);
            }
        }
    }
}
