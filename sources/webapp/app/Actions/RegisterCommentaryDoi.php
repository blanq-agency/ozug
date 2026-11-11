<?php

namespace App\Actions;

use App\Services\CommentaryTree;
use App\Services\DataCite;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Contracts\Entries\Entry;

class RegisterCommentaryDoi extends Action
{
    public static function title()
    {
        return __('Register DOI');
    }

    public function visibleTo($item)
    {
        return $this->context['view'] === 'form'
            && $item instanceof Entry
            && $item->collectionHandle() === 'commentaries'
            && $item->blueprint()->handle() === 'commentary';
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
        return __('Register DOI');
    }

    public function confirmationText()
    {
        return __('A new draft DOI will be registered with DataCite for the current version of this commentary and saved to this entry. Are you sure?');
    }

    protected function fieldItems()
    {
        $entry = $this->items->first();
        $datacite = new DataCite;
        $choosing = ! $entry->hasOrigin() && ! $entry->get('doi_slug');
        $code = CommentaryTree::findLegalDomainAncestor($entry, $entry->locale())?->value('doi_code') ?: '{code}';
        $preview = $datacite->doi(
            $code.'-'.($choosing ? '{slug}' : $datacite->shortSlug($entry)),
            $entry->locale(),
            $entry->lastModified(),
        );

        return collect([
            'doi_preview' => [
                'type' => 'html',
                'display' => __('DOI'),
                'html' => '<code>'.e($preview).'</code>',
            ],
        ])
            ->when($choosing, fn ($fields) => $fields->put('slug', [
                'type' => 'slug',
                'display' => __('DOI Slug'),
                'generate' => false,
                'default' => $datacite->shortSlug($entry),
                'validate' => ['required', 'regex:/^[a-z0-9-]+$/', 'max:30'],
            ]))
            ->all();
    }

    public function run($entries, $values)
    {
        $entry = $entries->first();

        if (! $entry->published()) {
            throw new RuntimeException(__('Only published commentaries can be registered, because the DOI has to point at a page a reader can open.'));
        }

        if ($entry->locale() !== 'de' && ! $entry->root()->data()->get('doi')) {
            throw new RuntimeException(__('Register the DOI for the German original first, because the DOI of its English version has to reference it.'));
        }

        if ($entry->hasWorkingCopy()) {
            throw new RuntimeException(__('This commentary has unpublished changes. Publish or discard them first, otherwise publishing them later would overwrite the DOI.'));
        }

        $legalDomain = CommentaryTree::findLegalDomainAncestor($entry, $entry->locale());

        if (! $legalDomain) {
            throw new RuntimeException(__('This commentary does not sit under a legislative act, so its DOI cannot be built.'));
        }

        if (! $legalDomain->data()->get('doi')) {
            throw new RuntimeException(__('Register the collection DOI for “:title” first, because the commentary\'s DOI has to reference it.', ['title' => $legalDomain->value('title')]));
        }

        $datacite = new DataCite;
        $slug = $values['slug'] ?? $datacite->shortSlug($entry);
        $doi = $datacite->registerCommentary($entry, $legalDomain, $slug);

        if (! $entry->hasOrigin()) {
            $entry->set('doi_slug', $slug);
        }

        $datacite->storeDoi($entry, $doi);

        return __('DOI :doi registered as a draft.', ['doi' => $doi]);
    }
}
