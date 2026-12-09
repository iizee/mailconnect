<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_admin_profile')]
#[Title('Get administrator profile')]
#[Description('Check the connection and return the display name of the signed-in administrator.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetAdminProfile extends AdminProfileTool {}
