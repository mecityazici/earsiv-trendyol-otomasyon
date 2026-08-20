<?php

declare(strict_types=1);

namespace Mlevent\Fatura\Traits;

use Mlevent\Fatura\Exceptions\InvalidArgumentException;

trait ImportableTrait
{
    /**
     * @deprecated Import state is now stored per object.
     * @var boolean
     */
    public static bool $isImported = false;

    /**
     * @deprecated Import state is now stored per object.
     * @var boolean
     */
    public static bool $isImportedDirty = false;

    /**
     * @deprecated Import state is now stored per object.
     * @var boolean
     */
    public static bool $isImportedSafe = false;

    /**
     * Import flags belong to an individual model. Static flags leaked one
     * import's state into every model created afterwards.
     */
    protected bool $importedState = false;
    protected bool $importedDirtyState = false;
    protected bool $importedSafeState = false;

    /**
     * Temporary state used only while a model's constructor is running.
     * The class key keeps nested imports isolated from one another.
     *
     * @var array<class-string, array{safe: bool}>
     */
    private static array $importConstructionState = [];

    /**
     * modelMap
     *
     * @param array $data
     */
    public static function modelMap(array $data): array
    {
        $reflectionModel     = new \ReflectionClass(get_called_class());
        $importedData        = $reflectionModel->newInstanceWithoutConstructor()->keyMapper($data, true);
        $constructParameters = $reflectionModel->getConstructor()->getParameters();

        $newData = [];
        foreach ($constructParameters as $param) {

            // modelle uyuşan parametreler
            if (isset($importedData[$param->name])) {

                // enum type veriler kontrol ediliyor, veri string olarak geliyorsa enum olarak değiştiriliyor
                $newData[$param->name] = (
                    $param->isDefaultValueAvailable() && $param->getDefaultValue() instanceof \UnitEnum && !$importedData[$param->name] instanceof \UnitEnum
                        ? get_class($param->getDefaultValue())::from($importedData[$param->name])
                        : $importedData[$param->name]
                );
            
            // içe aktarılan veride eksik olan ancak modelde default bulunan parametreler
            } else {
                if (!$param->isDefaultValueAvailable()) {
                    throw new InvalidArgumentException("Parametre eksik gönderildi: {$param->name}", $data, $constructParameters);
                }
                $newData[$param->name] = $param->getDefaultValue();
            }
        }
        return $newData;
    }

    /**
     * importFromApi
     *
     * @param array $data
     */
    public static function importFromApi(array $data)
    {
        return self::importModel($data, true);
    }

    /**
     * import
     *
     * @param array $data
     */
    public static function import(array $data)
    {
        return self::importModel($data, false);
    }

    /**
     * Keep the constructor call direct so strict scalar type handling remains
     * identical to normal model construction. The temporary state is restored
     * even when mapping or construction throws.
     */
    private static function importModel(array $data, bool $safe)
    {
        $modelClass = get_called_class();
        $previousState = self::$importConstructionState[$modelClass] ?? null;
        self::$importConstructionState[$modelClass] = ['safe' => $safe];

        try {
            $model = new $modelClass(...self::modelMap($data));
            $model->importedState = true;
            $model->importedSafeState = $safe;
            return $model;
        } finally {
            if ($previousState === null) {
                unset(self::$importConstructionState[$modelClass]);
            } else {
                self::$importConstructionState[$modelClass] = $previousState;
            }
        }
    }

    /**
     * @return array{safe: bool}|null
     */
    private function importConstructionState(): ?array
    {
        return self::$importConstructionState[static::class] ?? null;
    }

    /**
     * isImported
     *
     * @return boolean
     */
    public function isImported(): bool
    {
        return $this->importedState || $this->importConstructionState() !== null;
    }

    /**
     * isImportedDirty
     *
     * @return boolean
     */
    public function isImportedDirty(): bool
    {
        return $this->importedState && $this->importedDirtyState;
    }

    /**
     * isImportedClean
     *
     * @return boolean
     */
    public function isImportedClean(): bool
    {
        return $this->isImported() && !$this->isImportedDirty();
    }

    /**
     * isImportedFromModel
     *
     * @return boolean
     */
    public function isImportedFromModel(): bool
    {
        if ($this->importedState) {
            return !$this->importedSafeState;
        }

        $constructionState = $this->importConstructionState();
        return $constructionState !== null && !$constructionState['safe'];
    }

    /**
     * isImportedSafe
     *
     * @return boolean
     */
    public function isImportedSafe(): bool
    {
        if ($this->importedState) {
            return $this->importedSafeState;
        }

        return $this->importConstructionState()['safe'] ?? false;
    }

    /**
     * @return void
     */
    protected function markImportedDirty(): void
    {
        $this->importedDirtyState = true;
    }
}
