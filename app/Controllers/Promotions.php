<?php

namespace App\Controllers;

use App\Models\Item;
use App\Models\Promotion;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\OSPOS;
use DateTimeImmutable;

require_once 'Secure_Controller.php';

class Promotions extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('items');
    }

    public function getIndex(): string
    {
        return $this->renderManage(null);
    }

    public function getEdit(int $id): string
    {
        $promotion = model(Promotion::class);
        $details   = $promotion->find($id);
        if ($details === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        $targets                  = $promotion->getTargets($id);
        $details['target_type']   = $targets['categories'] !== [] ? 'categories' : 'items';
        $details['target_values'] = $targets['categories'] !== [] ? $targets['categories'] : array_map('strval', $targets['itemIds']);

        return $this->renderManage($details);
    }

    public function postCreate(): RedirectResponse|string
    {
        return $this->savePromotion(null);
    }

    public function postUpdate(int $id): RedirectResponse|string
    {
        if (model(Promotion::class)->find($id) === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->savePromotion($id);
    }

    private function renderManage(?array $editing): string
    {
        $promotion  = model(Promotion::class);
        $items      = model(Item::class)->get_all()->getResultArray();
        $categories = [];

        foreach ($items as $item) {
            if ($item['category'] !== '') {
                $categories[$item['category']] = $item['category'];
            }
        }
        ksort($categories);

        return view('promotions/manage', [
            'promotions' => $promotion->orderBy('id', 'DESC')->findAll(),
            'items'      => $items,
            'categories' => $categories,
            'editing'    => $editing,
            'withPoints' => ! empty(config(OSPOS::class)->settings['customer_reward_enable']) || (float) ($editing['bonus_points'] ?? 0) > 0,
        ]);
    }

    private function savePromotion(?int $id): RedirectResponse|string
    {
        $formUrl    = $id === null ? 'promotions' : 'promotions/edit/' . $id;
        $name       = trim((string) $this->request->getPost('name'));
        $percent    = trim((string) $this->request->getPost('percent'));
        $percent    = $percent === '' ? '0' : $percent;
        $points     = trim((string) $this->request->getPost('bonus_points'));
        $points     = $points === '' ? '0' : $points;
        $startsOn   = trim((string) $this->request->getPost('starts_on'));
        $endsOn     = trim((string) $this->request->getPost('ends_on'));
        $targetType = (string) $this->request->getPost('target_type');
        $targets    = $this->request->getPost('targets');

        if ($name === '' || mb_strlen($name) > 150
                         || ! preg_match('/^\d{1,3}(?:\.\d{1,4})?$/D', $percent)
                         || ! preg_match('/^\d{1,5}(?:\.\d{1,2})?$/D', $points)
                         || (bccomp($percent, '0', 4) <= 0 && bccomp($points, '0', 2) <= 0) || bccomp($percent, '100', 4) > 0
                         || ! $this->validDate($startsOn) || ! $this->validDate($endsOn)
                         || ($startsOn !== '' && $endsOn !== '' && $startsOn > $endsOn)
                         || ! in_array($targetType, ['items', 'categories'], true)
                         || ! is_array($targets) || $targets === []) {
            return redirect()->to($formUrl)->with('error', lang('Promotions.invalid'));
        }

        $items        = model(Item::class)->get_all()->getResultArray();
        $validTargets = [];

        foreach ($items as $item) {
            $value = $targetType === 'items' ? (string) $item['item_id'] : $item['category'];
            if ($value !== '') {
                $validTargets[$value] = true;
            }
        }
        $selectedTargets = [];

        foreach ($targets as $target) {
            if (! is_string($target) || ! isset($validTargets[$target])) {
                return redirect()->to($formUrl)->with('error', lang('Promotions.invalid'));
            }
            $selectedTargets[$target] = $target;
        }

        if ($this->request->getPost('confirmed') !== '1') {
            $targetColumn  = $targetType === 'items' ? 'item_id' : 'category';
            $affectedItems = db_connect()->table('items')->where('deleted', 0)
                ->whereIn($targetColumn, array_values($selectedTargets))->orderBy('name')->get()->getResultArray();

            return view('promotions/preview', [
                'name'       => $name,
                'percent'    => $percent,
                'points'     => $points,
                'startsOn'   => $startsOn,
                'endsOn'     => $endsOn,
                'targetType' => $targetType,
                'targets'    => array_values($selectedTargets),
                'items'      => $affectedItems,
                'id'         => $id,
            ]);
        }

        $promotion = model(Promotion::class);
        $saved     = $id === null
            ? $promotion->createWithTargets($name, $percent, $startsOn ?: null, $endsOn ?: null, $targetType, array_values($selectedTargets), (int) $this->employee->get_logged_in_employee_info()->person_id, $points)
            : $promotion->updateWithTargets($id, $name, $percent, $startsOn ?: null, $endsOn ?: null, $targetType, array_values($selectedTargets), $points);
        if (! $saved) {
            return redirect()->to($formUrl)->with('error', lang('Promotions.save_failed'));
        }

        return redirect()->to('promotions')->with('success', lang($id === null ? 'Promotions.saved' : 'Promotions.updated'));
    }

    public function postDeactivate(int $id): RedirectResponse
    {
        model(Promotion::class)->update($id, ['active' => 0]);

        return redirect()->to('promotions');
    }

    public function getDetails(int $id): string
    {
        $promotion = model(Promotion::class);
        $details   = $promotion->find($id);
        if ($details === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('promotions/details', [
            'promotion' => $details,
            'targets'   => $promotion->getTargets($id),
        ]);
    }

    private function validDate(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
