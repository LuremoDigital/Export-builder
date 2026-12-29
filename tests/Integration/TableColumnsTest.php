<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineAttributeHtmlEvent;
use craft\events\RegisterElementTableAttributesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\Users;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\TableColumnHelper;
use yii\base\Event;

/**
 * The export with the columns of the element list.
 */
final class TableColumnsTest extends IntegrationTestCase
{
    /** @var callable[] */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        array_map(static fn(callable $undo): mixed => $undo(), array_reverse($this->cleanup));
        parent::tearDown();
    }

    public function testNativeColumnsHoldDataAndNotOnlyWhatFitsInTheList(): void
    {
        $user = $this->user('table-user', 'Mila Jansen');
        $rows = $this->rows(User::class, '*', ['email', 'fullName', 'status', 'dateCreated', 'isCredentialed', 'id'], User::find()->id($user->id)->status(null));

        self::assertSame([[
            'User' => 'Mila Jansen',
            'Email' => 'table-user@example.test',
            'Full Name' => 'Mila Jansen',
            'Status' => 'Inactive',
            'Date Created' => $user->dateCreated->format('Y-m-d H:i:s'),
            'Credentialed' => 'false',
            'ID' => $user->id,
        ]], $rows);
    }

    public function testWithoutAChoiceTheDefaultColumnsOfTheListAreUsed(): void
    {
        $labels = array_column(TableColumnHelper::columns(User::class, '*', null), 'columnLabel');

        self::assertSame(['User', 'Status', 'Full Name', 'Email', 'Date Created', 'Last Login'], $labels);
        self::assertSame(['User'], array_column(TableColumnHelper::columns(User::class, '*', []), 'columnLabel'));
        self::assertSame(['User', 'Email'], array_column(TableColumnHelper::columns(User::class, '*', ['password', 'email']), 'columnLabel'));
    }

    public function testColumnsOfAnotherPluginHaveTheirTextWithoutHtml(): void
    {
        $register = static function(RegisterElementTableAttributesEvent $event): void {
            $event->tableAttributes['debBadge'] = ['label' => 'Badge'];
        };
        $define = static function(DefineAttributeHtmlEvent $event): void {
            if ($event->attribute === 'debBadge') {
                $event->html = '<ul><li><b>=Gold</b> &amp;</li><li>Silver</li></ul>';
            }
        };
        Event::on(User::class, User::EVENT_REGISTER_TABLE_ATTRIBUTES, $register);
        Event::on(User::class, User::EVENT_DEFINE_ATTRIBUTE_HTML, $define);
        $this->cleanup[] = static fn(): bool => Event::off(User::class, User::EVENT_REGISTER_TABLE_ATTRIBUTES, $register);
        $this->cleanup[] = static fn(): bool => Event::off(User::class, User::EVENT_DEFINE_ATTRIBUTE_HTML, $define);

        // It also may not become a formula in a spreadsheet.
        self::assertSame("'=Gold & Silver", $this->rows(User::class, '*', ['debBadge'], User::find()->limit(1))[0]['Badge']);
    }

    public function testCustomFieldsOfSeveralEntryTypes(): void
    {
        $text = $this->field(PlainText::class, 'debText');
        $other = $this->field(PlainText::class, 'debOther');
        $price = $this->field(Number::class, 'debPrice', ['decimals' => 2]);
        $people = $this->field(Users::class, 'debPeople', ['sources' => '*']);

        // "summary" is another field in each of the types. Craft's list fills both of its columns for every entry.
        $first = $this->entryType('debFirst', [[$text, 'summary'], [$price, null], [$people, null]]);
        $second = $this->entryType('debSecond', [[$other, 'summary']]);
        $section = $this->section([$first, $second]);
        $users = [$this->user('table-one', 'Mila Jansen')->id, $this->user('table-two', 'Tom Becker')->id];
        $this->entry($section, $first, 'One', ['summary' => 'first text', 'debPrice' => 10.5, 'debPeople' => $users]);
        $this->entry($section, $second, 'Two', ['summary' => 'second text']);

        $source = "section:$section->uid";
        $keys = [];
        foreach (Craft::$app->getElementSources()->getSourceTableAttributes(Entry::class, $source) as $key => $attribute) {
            $keys[$attribute['label'] . (isset($keys[$attribute['label']]) ? ' 2' : '')] = $key;
        }
        $rows = $this->rows(
            Entry::class,
            $source,
            [$keys['Summary'], $keys['Summary 2'], $keys['debPrice'], $keys['debPeople'], 'type', 'link'],
            Entry::find()->sectionId($section->id)->orderBy(['title' => SORT_ASC])
        );

        self::assertCount(2, $rows);
        self::assertSame(['One', 'first text', 'first text', 10.5, 'Mila Jansen, Tom Becker', 'Deb First'], array_slice(array_values($rows[0]), 0, 6));
        self::assertSame(['Two', 'second text', 'second text', '', '', 'Deb Second'], array_slice(array_values($rows[1]), 0, 6));
        self::assertStringEndsWith('deb-table/one', $rows[0]['Link']);
    }

    public function testAMoneyFieldHoldsItsAmountAndCurrency(): void
    {
        $price = $this->field(Money::class, 'debMoney', ['currency' => 'EUR']);
        $type = $this->entryType('debPriced', [[$price, null]]);
        $section = $this->section([$type]);
        foreach (['One' => \Money\Money::EUR(1234), 'Two' => \Money\Money::EUR(0), 'Three' => null] as $title => $value) {
            $this->entry($section, $type, $title, ['debMoney' => $value]);
        }

        $source = "section:$section->uid";
        $attributes = Craft::$app->getElementSources()->getSourceTableAttributes(Entry::class, $source);
        $key = (string)array_search('debMoney', array_map(strval(...), array_combine(array_keys($attributes), array_column($attributes, 'label'))), true);
        $rows = $this->rows(Entry::class, $source, [$key], Entry::find()->sectionId($section->id)->orderBy(['elements.id' => SORT_ASC]));

        self::assertSame(['One' => 'EUR 12.34', 'Two' => 'EUR 0.00', 'Three' => ''], array_column($rows, 'debMoney', 'Entry'));
    }

    public function testAMistakeAfterTheFirstPartOfAFieldIsReported(): void
    {
        $type = $this->entryType('debPlain', []);
        $section = $this->section([$type]);
        $this->entry($section, $type, 'One', []);
        $warning = fn(string $text): ?string => $this->runExport($this->template([
            'elementType' => 'entries',
            'filters' => ['sourceUid' => $section->uid],
            'fields' => [['fieldPath' => 'custom:1', 'columnLabel' => 'Contact', 'settings' => ['template' => $text]]],
        ]))->errorMessage;

        self::assertStringContainsString('“Contact” is not complete', (string)$warning('Mail {author.emali}'));
        self::assertNull($warning('Mail {author.email}'));
        // The editor does not offer this one, but it works.
        self::assertNull($warning('{author.username}'));

        $entry = Entry::find()->sectionId($section->id)->one();
        $entry->setAuthorIds([]);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry, false));
        self::assertNull(Entry::find()->sectionId($section->id)->one()->getAuthor());
        self::assertNull($warning('Mail {author.email}'));
        self::assertNotNull($warning('Mail {author.emali}'));
    }

    /** Every column that Craft and Commerce offer has to work. */
    public function testEveryAvailableColumnCanBeExported(): void
    {
        $this->user('table-user', 'Mila Jansen');

        foreach (CapabilityHelper::supportedElementTypes() as $type) {
            $attributes = Craft::$app->getElementSources()->getAvailableTableAttributes($type['class']);
            $rows = $this->rows($type['class'], '*', array_map(strval(...), array_keys($attributes)), $type['class']::find()->status(null)->limit(20));
            foreach ($rows as $row) {
                self::assertCount(count(array_unique(['title', ...array_keys($attributes)])), $row);
                self::assertSame($row, array_filter($row, is_scalar(...)));
                self::assertDoesNotMatchRegularExpression('/<(?:div|span|a|svg|craft-)\b/i', implode(' ', $row));
            }
        }
    }

    /**
     * @param class-string $elementType
     * @param string[] $attributes
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $elementType, string $source, array $attributes, mixed $query): array
    {
        return $this->plugin()->get('exports')->exportTableColumns($query, TableColumnHelper::columns($elementType, $source, $attributes));
    }

    private function user(string $name, string $fullName): User
    {
        $user = new User(['username' => $name, 'email' => "$name@example.test", 'fullName' => $fullName]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $this->cleanup[] = static fn(): bool => Craft::$app->getElements()->deleteElement($user, true);

        return User::find()->id($user->id)->status(null)->one();
    }

    /** @param array<string, mixed> $config */
    private function field(string $class, string $handle, array $config = []): object
    {
        $field = new $class($config + ['name' => $handle, 'handle' => $handle]);
        self::assertTrue(Craft::$app->getFields()->saveField($field), json_encode($field->getErrors()) ?: '');
        $this->cleanup[] = static fn(): bool => Craft::$app->getFields()->deleteField($field);

        return $field;
    }

    /** @param array<int, array{object, ?string}> $fields a field and its own handle in this type */
    private function entryType(string $handle, array $fields): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [
            new EntryTitleField(),
            ...array_map(static fn(array $field): CustomField => new CustomField(
                $field[0],
                $field[1] !== null ? ['handle' => $field[1], 'label' => ucfirst($field[1])] : []
            ), $fields),
        ]])]);
        $type = new EntryType(['name' => ucwords(strtolower(preg_replace('/([A-Z])/', ' $1', $handle))), 'handle' => $handle, 'hasTitleField' => true]);
        $type->setFieldLayout($layout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($type), json_encode($type->getErrors()) ?: '');
        $this->cleanup[] = static fn(): bool => Craft::$app->getEntries()->deleteEntryType($type);

        return $type;
    }

    /** @param EntryType[] $types */
    private function section(array $types): Section
    {
        $section = new Section(['name' => 'Deb table', 'handle' => 'debTable', 'type' => Section::TYPE_CHANNEL]);
        $section->setEntryTypes($types);
        $section->setSiteSettings(array_map(static fn(int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => 'deb-table/{slug}',
            'enabledByDefault' => true,
        ]), Craft::$app->getSites()->getAllSiteIds()));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()) ?: '');
        $this->cleanup[] = static fn(): bool => Craft::$app->getEntries()->deleteSection($section);

        return $section;
    }

    /** @param array<string, mixed> $values */
    private function entry(Section $section, EntryType $type, string $title, array $values): void
    {
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'title' => $title, 'authorId' => User::find()->admin()->one()->id]);
        $entry->setFieldValues($values);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()) ?: '');
        $this->cleanup[] = static fn(): bool => Craft::$app->getElements()->deleteElement($entry, true);
    }
}
