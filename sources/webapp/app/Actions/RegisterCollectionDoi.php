<?php

namespace App\Actions;

use App\Services\CommentaryTree;
use App\Services\DataCite;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Contracts\Entries\Entry;

class RegisterCollectionDoi extends Action
{
    public static function title()
    {
        return __('Register Collection DOI');
    }

    public function visibleTo($item)
    {
        return $this->context['view'] === 'form'
            && $item instanceof Entry
            && $item->collectionHandle() === 'commentaries'
            && $item->blueprint()->handle() === 'legal_domain';
    }

    public function visibleToBulk($items)
    {
        return false;
    }

    public function authorize($user, $entry)
    {
        return $user->can('publish', $entry);
    }

    public function buttonText()
    {
        return __('Register Collection DOI');
    }

    public function confirmationText()
    {
        return __('A new draft DOI will be registered with DataCite for the current version of this collection and saved to this entry. Are you sure?');
    }

    protected function fieldItems()
    {
        $entry = $this->items->first();
        $datacite = new DataCite;
        $date = rescue(fn () => $datacite->collectionDate(CommentaryTree::getCommentariesForLegalDomain($entry, $entry->locale())), report: false);
        $choosing = ! $entry->hasOrigin() && ! $entry->get('doi_code');

        return collect()
            ->when($date, fn ($fields) => $fields->put('doi_preview', [
                'type' => 'html',
                'display' => __('DOI'),
                'html' => '<code>'.e($datacite->doi($entry->value('doi_code') ?: '{code}', $entry->locale(), $date)).'</code>',
            ]))
            ->when($choosing, fn ($fields) => $fields->put('code', [
                'type' => 'text',
                'display' => __('DOI Code'),
                'validate' => ['required', 'regex:/^[a-z0-9-]+$/'],
            ]))
            ->all();
    }

    public function run($entries, $values)
    {
        $entry = $entries->first();

        if (! $entry->published()) {
            throw new RuntimeException(__('Only published legislative acts can be registered, because the DOI has to point at a page a reader can open.'));
        }

        if ($entry->locale() !== 'de' && ! $entry->root()->data()->get('doi')) {
            throw new RuntimeException(__('Register the DOI for the German original first, because the DOI of its English version has to reference it.'));
        }

        if ($entry->hasWorkingCopy()) {
            throw new RuntimeException(__('This legislative act has unpublished changes. Publish or discard them first, otherwise publishing them later would overwrite the DOI.'));
        }

        $commentaries = CommentaryTree::getCommentariesForLegalDomain($entry, $entry->locale());

        if (isset($values['code'])) {
            $taken = CommentaryTree::getLegalDomainEntries('de')->first(fn ($act) => $act->get('doi_code') === $values['code']);

            if ($taken) {
                throw new RuntimeException(__('“:title” already uses the DOI code “:code”. Choose a different one.', ['title' => $taken->value('title'), 'code' => $values['code']]));
            }

            $entry->set('doi_code', $values['code']);
        }

        $datacite = new DataCite;
        $doi = $datacite->registerCollection($entry, $commentaries);
        $datacite->storeDoi($entry, $doi);

        return __('DOI :doi registered as a draft.', ['doi' => $doi]);
    }
}
