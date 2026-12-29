<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\GuestSeries;

use Magento\Email\Model\Template;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\OptionSourceInterface;

class Templates implements OptionSourceInterface
{
    public const FIRST = 'kramkit_acr_series_first';
    public const FOLLOWUP = 'kramkit_acr_series_followup';
    private const BUILT_IN = [self::FIRST, self::FOLLOWUP];

    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    public function toOptionArray(): array
    {
        $choices = [
            ['value' => self::FIRST, 'label' => __('Guest Cart Marketing')],
            ['value' => self::FOLLOWUP, 'label' => __('Guest Cart Marketing Follow-up')],
        ];
        foreach ($this->custom() as $row) {
            $choices[] = ['value' => (string)$row['template_id'], 'label' => $row['template_code']];
        }
        return $choices;
    }

    /** Keep existing permissions for the original defaults and bind overrides to the selected content. */
    public function revision(array $templates): ?string
    {
        $ids = [];
        $defaults = [];
        foreach ($templates as $step => $code) {
            $defaults[] = $step === 0 ? self::FIRST : self::FOLLOWUP;
            if (!in_array($code, self::BUILT_IN, true)) {
                if (!preg_match('/^[1-9][0-9]{0,9}$/D', $code)) {
                    return null;
                }
                $ids[$code] = $code;
            }
        }
        if ($templates === $defaults) {
            return '';
        }
        $contents = $ids ? $this->custom(array_values($ids)) : [];
        if (count($contents) !== count($ids)) {
            return null;
        }
        return hash('sha256', json_encode([$templates, $contents], JSON_THROW_ON_ERROR));
    }

    private function custom(array $ids = []): array
    {
        $db = $this->resources->getConnection();
        $columns = ['template_id', 'template_code'];
        if ($ids) {
            $columns = array_merge($columns, ['template_text', 'template_subject', 'template_styles', 'modified_at']);
        }
        $select = $db->select()->from($this->resources->getTableName('email_template'), $columns)
            ->where('template_type = ?', Template::TYPE_HTML)
            ->where('orig_template_code IN (?)', self::BUILT_IN)
            ->where('LOCATE(?, template_text) > 0', 'open_url')
            ->where('LOCATE(?, template_text) > 0', 'unsubscribe_url')
            ->order(['template_code ASC', 'template_id ASC']);
        if ($ids) {
            $select->where('template_id IN (?)', $ids);
        }
        return $db->fetchAll($select);
    }
}
