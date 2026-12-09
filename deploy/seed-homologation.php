<?php

use App\Modules\IdentityAccess\Application\Contracts\MembershipActor;
use App\Modules\IdentityAccess\Application\Data\UserData;
use App\Modules\IdentityAccess\Application\Data\UserDetails;
use App\Modules\IdentityAccess\Application\UseCases\CreateUser;
use App\Modules\IdentityAccess\Application\UseCases\RegisterOrganizationWithOwner;
use Illuminate\Contracts\Console\Kernel;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('app.env') !== 'staging' || config('app.url') !== 'https://api-bacurim.homolog.test:8443' || ! getenv('HOMOLOGATION_PASSWORD')) {
    throw new RuntimeException('Synthetic provisioning is restricted to isolated homologation.');
}
$results = [];
foreach (['owner', 'other'] as $name) {
    $user = app(CreateUser::class)->execute(new UserDetails('Synthetic '.$name, $name.'@homolog.test'), getenv('HOMOLOGATION_PASSWORD'));
    app()->instance(MembershipActor::class, new class($user) implements MembershipActor
    {
        public function __construct(private UserData $user) {}

        public function identity(): UserData
        {
            return $this->user;
        }
    });
    app()->forgetInstance(RegisterOrganizationWithOwner::class);
    $member = app(RegisterOrganizationWithOwner::class)->execute('Synthetic '.$name);
    $results[$name] = ['user' => $user->publicId, 'organization' => $member->organizationPublicId];
}
echo json_encode($results, JSON_THROW_ON_ERROR);
