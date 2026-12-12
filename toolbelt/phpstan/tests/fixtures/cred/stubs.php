<?php

namespace {
    class Civi
    {
        public static function service($id): mixed {}
        public static function dispatcher(): \Civi\Core\CiviEventDispatcherInterface {}
    }

    class CRM_Core_DAO {}
    class CRM_Widget_DAO_Item extends CRM_Core_DAO {}
}

namespace Civi\Core {
    interface HookInterface {}
    interface CiviEventDispatcherInterface {}
}

namespace Civi\Crypto {
    class CryptoToken
    {
        public function encrypt($plainText, $keyIdOrTag): string {}
    }
}

namespace Symfony\Component\DependencyInjection {
    class ContainerBuilder {}
}
