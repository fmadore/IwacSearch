<?php
declare(strict_types=1);

/**
 * Runtime declarations for the handful of Omeka interfaces the unit tests
 * need to instantiate a test double for.
 *
 * Omeka S is not a composer dependency of this module (it's the application
 * the module is installed INTO), so its classes don't exist in `vendor/`.
 * Static analysis loads the released Omeka 4.2.1 tree instead
 * (tools/phpstan/bootstrap.php); PHPUnit runs standalone, without Omeka, so
 * it needs these declarations to exist at runtime, and only for the seams a
 * test constructs a fake of.
 *
 * Keep this file minimal and keep the signatures those of Omeka 4.2.1 and
 * its Laminas — a divergence here would let a test pass against a shape
 * production never sees. It is excluded from the PHPStan run (see
 * phpstan.neon), where the real classes are loaded and would collide.
 */

namespace Omeka\Settings {
    if (!interface_exists(SettingsInterface::class)) {
        interface SettingsInterface
        {
            public function set($id, $value);

            public function get($id, $default = null);

            public function delete($id);
        }
    }
}

namespace Laminas\View\Renderer {
    if (!class_exists(PhpRenderer::class)) {
        // Helpers resolve through __call in production; a test double extends
        // this and declares the one helper it answers (see IwacLocaleTest).
        class PhpRenderer
        {
            public function render($nameOrModel, $values = null)
            {
            }
        }
    }
}

namespace Laminas\View\Helper {
    if (!class_exists(AbstractHelper::class)) {
        abstract class AbstractHelper
        {
            /** @var \Laminas\View\Renderer\PhpRenderer|null */
            protected $view;

            public function setView(\Laminas\View\Renderer\PhpRenderer $view)
            {
                $this->view = $view;
                return $this;
            }

            /** @return \Laminas\View\Renderer\PhpRenderer */
            public function getView()
            {
                return $this->view;
            }
        }
    }
}

// The two base classes the ACL contract test needs to load the module class
// and reflect on the controllers (tests/php/Controller/AclContractTest.php).
// Empty on purpose: the test reads constants and the classes' OWN public
// methods, never anything inherited, so nothing here can mask a mismatch.
namespace Omeka\Module {
    if (!class_exists(AbstractModule::class)) {
        abstract class AbstractModule
        {
        }
    }
}

namespace Laminas\Mvc\Controller {
    if (!class_exists(AbstractActionController::class)) {
        abstract class AbstractActionController
        {
        }
    }
}

// What the page block's onHydrate() touches (tests/php/Site/BlockHydrationTest.php):
// that method is where an editor's HTML is purified and an unsafe filter is
// refused, so the wiring is tested, not only the rules it calls.
namespace Omeka\Site\BlockLayout {
    if (!class_exists(AbstractBlockLayout::class)) {
        abstract class AbstractBlockLayout
        {
        }
        interface TemplateableBlockLayoutInterface
        {
        }
    }
}

namespace Omeka\Entity {
    if (!class_exists(SitePageBlock::class)) {
        class SitePageBlock
        {
            protected $data;

            public function setData($data)
            {
                $this->data = $data;
            }

            public function getData()
            {
                return $this->data;
            }
        }
    }
}

namespace Omeka\Stdlib {
    if (!class_exists(ErrorStore::class)) {
        class ErrorStore
        {
            protected $errors = [];

            public function addError($key, $message)
            {
                $this->errors[$key][] = $message;
            }

            public function getErrors()
            {
                return $this->errors;
            }
        }

        class HtmlPurifier
        {
            public function purify($html)
            {
                return $html;
            }
        }
    }
}

// What the two factories that wire the pending-change exclusion need
// (tests/php/Service/PendingChangeWiringTest.php).
namespace Psr\Container {
    if (!interface_exists(ContainerInterface::class)) {
        interface ContainerInterface
        {
            public function get(string $id);

            public function has(string $id): bool;
        }
    }
}

namespace Laminas\ServiceManager\Factory {
    if (!interface_exists(FactoryInterface::class)) {
        interface FactoryInterface
        {
            public function __invoke(\Psr\Container\ContainerInterface $container, $requestedName, ?array $options = null);
        }
    }
}

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            public function fetchFirstColumn(string $query, array $params = [], $types = []): array
            {
                return [];
            }
        }
    }
}
