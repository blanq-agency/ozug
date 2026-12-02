<?php

namespace App\Http\Controllers\Frontend;

use App\Jobs\GenerateCommentaryPdf;
use App\Jobs\GenerateLegalDomainPdf;
use Carbon\Carbon;
use ZipStream\ZipStream;
use TOC\MarkupFixer;
use Statamic\View\View;
use Jfcherng\Diff\Differ;
use Statamic\Facades\User;
use Statamic\Data\AugmentedCollection;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Entry;
use Statamic\Fields\Value;
use Statamic\CP\LivePreview;
use App\Http\Controllers\Controller;
use Textandbytes\Converter\SharedUniqueSlugifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Statamic\Modifiers\CoreModifiers;
use Jfcherng\Diff\Factory\RendererFactory;
use Jfcherng\Diff\Renderer\RendererConstant;
use PragmaRX\Yaml\Package\Facade as YamlFacade;
use Statamic\Facades\Term;
use Textandbytes\Converter\Converter;
use Textandbytes\Converter\TocBuilder;

class CommentariesController extends Controller
{
    public function show($locale, $commentarySlug, $versionTimestamp = null, $versionComparisonResult = null)
    {
        $isLivePreview = request()->statamicToken();

        // Handle Live Preview in CP
        if($isLivePreview) {
            $livePreview = new LivePreview();
            $entry = $livePreview->item(app()->request->statamicToken());
            $commentaryData = $entry->toArray();
            $commentaryData['doi'] = $entry->data()->get('doi');
        }
        // Handle frontend
        else {
            // locate the commentary with the given slug
            $entry = Entry::query()
                ->where('collection', 'commentaries')
                ->where('locale', $locale)
                ->where('slug', $commentarySlug)
                ->first();

            // return 404 if commentary is not found
            if (!$entry) {
                abort(404);
            }

            // Create a unique cache key based on the request parameters
            $navVersion = Cache::get('nav-version', 0);
            $cacheKey = "commentary_view:{$locale}:{$commentarySlug}:{$entry->get('updated_at')}:{$navVersion}:{$versionTimestamp}:" . ($versionComparisonResult ? md5($versionComparisonResult) : '');

            // Check if the view is already cached
            if (config('app.env') !== 'local' && Cache::has($cacheKey)) {
                return Cache::get($cacheKey);
            }

            if ($versionTimestamp) {
                // return 404 if revision file is not found
                $commentaryRevisionBasePath = $this->_getCommentaryRevisionBasePath($locale, $entry->id());
                $revisionFile = $commentaryRevisionBasePath . '/' . $versionTimestamp . '.yaml';
                if (!File::exists($revisionFile)) {
                    abort(404);
                }

                // get the revision data for the given timestamp
                $commentaryData = $this->_getRevisionDataFromRevisionFile($revisionFile, $locale);
            }
            else {
                // We need to save the licenses before converting the entry to an array,
                // because otherwise the licenses will be converted to an array of IDs
                // and will not be loopable in the antlers template.
                $licenses = $entry['licenses'];

                $commentaryData = $entry->toArray();

                // Set original licenses back to the commentary data.
                $commentaryData['licenses'] = $licenses;

                $commentaryData['doi'] = $entry->data()->get('doi');
            }

            // do not show unpublished commentaries to unauthenticated users on the frontend
            if ($commentaryData['status'] !== 'published' && !User::current()) {
                abort(404);
            }
        }

        if ($commentaryData['blueprint']['handle'] === 'commentary') {
            // get the assigned authors and editors from their ids
            $commentaryData['assigned_authors'] = $this->_getUsers($commentaryData['assigned_authors'] ?? null, ['id', 'slug', 'name']);
            $commentaryData['assigned_editors'] = $this->_getUsers($commentaryData['assigned_editors'] ?? null, ['id', 'slug', 'name']);

            // get the additional documents
            $commentaryData['additional_documents'] = $this->_getDocuments($commentaryData['additional_documents'] ?? null, ['id', 'url', 'title']);

            // return the first original language (default to German) since only one original language can be assigned to a commentary
            $commentaryData['original_language'] = ($commentaryData['original_language'] && is_array($commentaryData['original_language']) && !empty($commentaryData['original_language']))
                ? $commentaryData['original_language'][0]
                : 'de';

            // generate formatted html markup for the language-specific 'content' field
            $content = &$commentaryData['content'];

            $toc = null;
            if (count($content) > 0) {
                $allTextContent = '';

                // Add anchor attributes to the heading elements. Share a single
                // slugifier across all blocks so duplicate headings get unique ids.
                $markupFixer = new MarkupFixer(null, new SharedUniqueSlugifier());
                foreach ($content as &$value) {
                    if ($value['type'] === 'text') {
                        $value['text'] = $markupFixer->fix($value['text']);
                        $allTextContent .= $value['text'];
                    }
                }

                // Generate table of contents from the heading elements.
                $toc = (new TocBuilder)->build($allTextContent);
            }

            $view = (new View)
                ->template('commentaries/show')
                ->layout('layout')
                ->with(array_merge([
                    'locale' => $locale,
                    'toc' => $toc,
                    'versionTimestamp' => $versionTimestamp,
                    'versionComparisonResult' => $versionComparisonResult,
                    'base_path_prefix' => '/' . $locale . '/',
                ], $commentaryData))
                ->render(); // Render to string.
        }
        else if ($commentaryData['blueprint']['handle'] === 'legal_domain') {
            $view = (new View)
                ->template('commentaries/legal-domain')
                ->layout('layout')
                ->with(array_merge(['locale' => $locale], $commentaryData))
                ->render(); // Render to string.
        }
        else if ($commentaryData['blueprint']['handle'] === 'outline') {
            $view = (new View)
                ->template('commentaries/outline')
                ->layout('layout')
                ->with(array_merge(['locale' => $locale], $commentaryData))
                ->render(); // Render to string.
        }
        else {
            abort(404);
        }

        $isPublished = ($commentaryData['status'] ?? null) === 'published';

        // Cache the generated view for 7 days. Unpublished commentaries (visible
        // to logged-in users only) must never be cached, because the cached copy
        // is returned before the status check above.
        if (config('app.env') !== 'local' && !$isLivePreview && $isPublished) {
            Cache::put($cacheKey, $view, now()->addDays(7));
        }

        $response = response($view);

        // Tells Statamic's static cache not to write unpublished commentaries
        // to public/static, where nginx would serve them to everyone.
        if (!$isPublished) {
            $response->header('X-Statamic-Draft', 'true');
        }

        return $response;
    }

    public function compareRevisions($locale, $commentaryId, $revisionTimestamp1, $revisionTimestamp2, $versionTimestamp = null)
    {
        // TODO: validate parameters

        // get the slug of the commentary
        $commentarySlug = Entry::query()
            ->where('collection', 'commentaries')
            ->where('locale', $locale)
            ->where('id', $commentaryId)
            ->first()
            ->toArray()['slug'];

        // get the html version of the 'content' field for each revision
        $commentaryRevisionBasePath = $this->_getCommentaryRevisionBasePath($locale, $commentaryId);
        $revision1 = $this->_getRevisionContentFromRevisionFile($commentaryRevisionBasePath . '/' . $revisionTimestamp1 . '.yaml', $locale);
        $revision2 = $this->_getRevisionContentFromRevisionFile($commentaryRevisionBasePath . '/' . $revisionTimestamp2 . '.yaml', $locale);

        // show footnotes inline before stripping tags
        $revision1['content'] = $this->_showFootnotesInline($revision1['content']);
        $revision2['content'] = $this->_showFootnotesInline($revision2['content']);

        /*
         * Append newlines after block element closing tags so that the revision
         * content can be diff'ed on a line-by-line basis.
         *
         * Note: The list of block element closing tags are the ones that are
         *       enabled in the Bard field menu. Any newly added block elements
         *       to the Bard field need to be added to this list.
         */
        $lineDelimiter = '\n';
        $blockElementClosingTags = ['</p>', '</h1>', '</h2>', '</h3>', '</h4>', '</h5>', '</h6>', '</ul>', '</ol>'];
        foreach ($blockElementClosingTags as $closingTag) {
            $revision1['content'] = str_replace($closingTag, $closingTag . $lineDelimiter, $revision1['content']);
            $revision2['content'] = str_replace($closingTag, $closingTag . $lineDelimiter, $revision2['content']);
        }

        // replace non-breaking spaces with regular spaces
        // $revision1['content'] = str_replace('&nbsp;', ' ', $revision1['content']);
        // $revision2['content'] = str_replace('&nbsp;', ' ', $revision2['content']);

        // strip html tags from the revision content
        $revision1['content'] = strip_tags($revision1['content']);
        $revision2['content'] = strip_tags($revision2['content']);

        // compare the revisions
        $versionComparisonResult = $this->_compareRevisions(
            $revision1['human_readable_timestamp'], explode($lineDelimiter, $revision1['content']),
            $revision2['human_readable_timestamp'], explode($lineDelimiter, $revision2['content'])
        );

        // redirect to the current commentary detail view and show the comparison result
        return $this->show($locale, $commentarySlug, $versionTimestamp, str_replace($lineDelimiter, '<br />', $versionComparisonResult));
    }

    public function downloadPdf($locale, $commentarySlug)
    {
        $entry = Entry::query()
            ->where('collection', 'commentaries')
            ->where('locale', $locale)
            ->where('slug', $commentarySlug)
            ->first();

        if (!$entry) {
            abort(404);
        }

        if ($entry['status'] !== 'published' && !User::current()) {
            abort(404);
        }

        $disk = Storage::disk('pdf');
        $path = "commentary/{$locale}/{$commentarySlug}.pdf";

        if ($disk->exists($path) && $disk->lastModified($path) < $entry->lastModified()->getTimestamp()) {
            $disk->delete($path);
        }

        if ($disk->exists($path)) {
            return response()->file($disk->path($path), [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "inline; filename=\"{$commentarySlug}.pdf\"",
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
        }

        GenerateCommentaryPdf::dispatch($entry->id(), $locale);

        return $this->pdfPending("/{$locale}/kommentierungen/{$commentarySlug}/print-status", 3, 120);
    }

    public function printStatus($locale, $commentarySlug)
    {
        $entry = Entry::query()
            ->where('collection', 'commentaries')
            ->where('locale', $locale)
            ->where('slug', $commentarySlug)
            ->first();

        if (!$entry) {
            abort(404);
        }

        if ($entry['status'] !== 'published' && !User::current()) {
            abort(404);
        }

        $disk = Storage::disk('pdf');

        if ($entry->blueprint()->handle() === 'legal_domain') {
            return response()->json([
                'ready' => $disk->exists("legal-domain/{$locale}/{$commentarySlug}/manifest.json"),
            ]);
        }

        $path = "commentary/{$locale}/{$commentarySlug}.pdf";

        return response()->json([
            'ready' => $disk->exists($path)
                && $disk->lastModified($path) >= $entry->lastModified()->getTimestamp(),
        ]);
    }

    protected function pdfPending($statusUrl, $interval, $timeout)
    {
        return response((new View)
            ->template('commentaries/print-pending')
            ->layout('layout')
            ->with([
                'title' => __('pdf_pending_title'),
                'status_url' => $statusUrl,
                'poll_interval' => $interval,
                'poll_timeout' => $timeout,
            ])
            ->render())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function downloadPreview($locale, $commentarySlug)
    {
        abort_unless(app()->environment('local'), 404);

        $entry = Entry::query()
            ->where('collection', 'commentaries')
            ->where('locale', $locale)
            ->where('slug', $commentarySlug)
            ->first();

        if (!$entry) {
            abort(404);
        }

        if ($entry['status'] !== 'published' && !User::current()) {
            abort(404);
        }

        return (new Converter)->entryToHtml($entry, ['text' => 'md']);
    }

    public function downloadLegalDomainPdf($locale, $legalDomainSlug)
    {
        $entry = Entry::query()
            ->where('collection', 'commentaries')
            ->where('locale', $locale)
            ->where('slug', $legalDomainSlug)
            ->first();

        if (!$entry || $entry->blueprint()->handle() !== 'legal_domain') {
            abort(404);
        }

        $disk = Storage::disk('pdf');
        $dir = "legal-domain/{$locale}/{$legalDomainSlug}";
        $manifestPath = "{$dir}/manifest.json";

        if (!$disk->exists($manifestPath)) {
            GenerateLegalDomainPdf::dispatch($entry->id(), $locale);

            return $this->pdfPending("/{$locale}/kommentierungen/{$legalDomainSlug}/print-status", 10, 3600);
        }

        $manifest = json_decode($disk->get($manifestPath), true);
        $files = $manifest['files'];

        if (count($files) === 1) {
            $filePath = $disk->path("{$dir}/{$files[0]}");

            if (!file_exists($filePath)) {
                abort(404);
            }

            return response()->file($filePath, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "inline; filename=\"{$files[0]}\"",
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
        }

        return response()->stream(function () use ($disk, $dir, $files, $legalDomainSlug) {
            $zip = new ZipStream(
                outputName: "{$legalDomainSlug}.zip",
                sendHttpHeaders: false,
            );

            foreach ($files as $filename) {
                $zip->addFileFromPath($filename, $disk->path("{$dir}/{$filename}"));
            }

            $zip->finish();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => "attachment; filename=\"{$legalDomainSlug}.zip\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    private function _showFootnotesInline($content) {
        $searchPattern = '/<footnote data-content=\"(.*?)\"><\/footnote>/i';
        $content = preg_replace_callback($searchPattern, function($matches) {
            return ' [' . strip_tags($matches[1]) . '] ';
        }, $content);
        return $content;
    }

    private function _getUsers($ids, $fieldsToInclude = null)
    {
        $users = [];
        if ($ids) {
            foreach ($ids as $id) {
                $user = User::query()
                    ->where('id', '=', $id)
                    ->first()
                    ->toArray();

                $users[] = $fieldsToInclude ? array_intersect_key($user, array_flip($fieldsToInclude)) : $user;
            }
        }
        return $users;
    }

    private function _getDocuments($assets, $fieldsToInclude = null)
    {
        return collect($assets)
            ->map(fn ($asset) => $fieldsToInclude ? array_intersect_key($asset, array_flip($fieldsToInclude)) : $asset)
            ->all();
    }

    private function _getCommentaryRevisionBasePath($locale, $commentaryId)
    {
        return config('statamic.revisions.path') . '/collections/commentaries/' . $locale . '/' . $commentaryId;
    }

    private function _getLocaleFormattedTimestamp($timestamp, $locale)
    {
        $format = ($locale === 'en' ? 'MM/DD/YYYY' : 'DD.MM.YYYY') . ' hh:mm:ss z';
        return Carbon::createFromTimestamp($timestamp)->isoFormat($format);
    }

    private function _getRevisionDataFromRevisionFile($revisionFile, $locale)
    {
        // extract the revision data from the revision yaml file
        $yaml = YamlFacade::instance();
        $revision = $yaml->parseFile($revisionFile);
        $revisionData = $revision['attributes']['data'];

        // include the id and slug in the revision data
        $revisionData['id'] = $revision['attributes']['id'];
        $revisionData['slug'] = $revision['attributes']['slug'];


        // The `blueprint` field is only the handle of the blueprint as string.
        // We are using `$commentaryData['blueprint']['handle']` in the `CommentariesController::show()` method.
        // So we need to convert the `blueprint` field to an array with the handle key.
        //
        // ? How can we query revision data like `Entry::query()`?
        if (isset($revisionData['blueprint'])) {
            $revisionData['blueprint'] = [
                'handle' => $revisionData['blueprint'],
            ];
        }

        if (empty($revisionData['blueprint'])) {
            // If there is no `blueprint` field in the revision data there must be an origin commentary.
            //
            // The `blueprint` field was originally taken from the origin commentary.
            // The `blueprint` can not change and therefore we can just query
            // the current original commentary of this revision.

            $originalCommentary = Entry::find($revisionData['id']);
            $revisionData['blueprint'] = $originalCommentary['blueprint'];

            // TODO: The other fields could potentially be changed in the revision.
            //       In the following code we are getting the values from the current original commentary.
            //       This is not quite correct as we should get the values from the revision data
            //       of the origin commentary. But this is out of scope for the current task.
            //
            // Plus this kind of revision is fundamentally broken,
            // because if we change some fields in the origin commentary which are inherited from children,
            // then the children are updated without any new revision.

            // * Some field may be missing in the following code. *

            if (empty($revisionData['title'])) {
                $revisionData['title'] = $originalCommentary['title'];
            }
            if (empty($revisionData['assigned_authors'])) {
                $revisionData['assigned_authors'] = collect($originalCommentary['assigned_authors'])
                    ->map(fn ($author) => $author['id']);
            }
            if (empty($revisionData['assigned_editors'])) {
                $revisionData['assigned_editors'] = collect($originalCommentary['assigned_editors'])
                    ->map(fn ($editor) => $editor['id']);
            }
            if (empty($revisionData['original_language'])) {
                $revisionData['original_language'] = $originalCommentary['original_language'];
            }
            if (empty($revisionData['legal_text'])) {
                $revisionData['legal_text'] = $originalCommentary['legal_text'];
            }
            if (empty($revisionData['doi'])) {
                $revisionData['doi'] = $originalCommentary->data()->get('doi');
            }
            if (empty($revisionData['licenses'])) {
                $revisionData['licenses'] = $originalCommentary['licenses'];
            }
            if (empty($revisionData['suggested_citation_long'])) {
                $revisionData['suggested_citation_long'] = $originalCommentary['suggested_citation_long'];
            }
            if (empty($revisionData['suggested_citation_short'])) {
                $revisionData['suggested_citation_short'] = $originalCommentary['suggested_citation_short'];
            }
        }

        if (gettype($revisionData['licenses'] ?? null) === 'string') {
            // Get the assigned license as object.
            $revisionData['licenses'] = Term::find('licenses::' . $revisionData['licenses']);
        }

        // convert the structured data from the 'content' and 'legal_text' fields into html
        $revisionData['content'] = $this->_augmentRevisionContent($revisionData);
        $revisionData['legal_text'] = empty($revisionData['legal_text'])
            ? null
            : (new CoreModifiers())->bardHtml($revisionData['legal_text']);

        $revisionData['last_modified'] = Carbon::createFromTimestamp($revision['date']);

        // include the human-readable timestamp of the revision in the revision data
        $revisionData['human_readable_timestamp'] = $this->_getLocaleFormattedTimestamp($revision['date'], $locale);

        // include the revision action as a placeholder for the status value
        $revisionData['status'] = $revision['action'] === 'publish' ? 'published' : 'revision';

        return $revisionData;
    }

    private function _augmentRevisionContent($revisionData)
    {
        $field = Blueprint::find('collections/commentaries/' . $revisionData['blueprint']['handle'])
            ?->field('content');

        if (!$field || empty($revisionData['content'])) {
            return [];
        }

        $value = new Value(
            $revisionData['content'],
            'content',
            $field->fieldtype(),
            Entry::find($revisionData['id'])
        );

        return (new AugmentedCollection(['content' => $value]))
            ->withShallowNesting()
            ->withEvaluation()
            ->toArray()['content'];
    }

    private function _getRevisionContentFromRevisionFile($revisionFile, $locale)
    {
        // open and parse the revision yaml file
        $yaml = YamlFacade::instance();
        $revision = $yaml->parseFile($revisionFile);

        // convert the structured data from the 'content' field into html
        $modifiers = new CoreModifiers();
        $revisionHtmlContent = $modifiers->bardHtml($revision['attributes']['data']['content']);

        return [
            'human_readable_timestamp' => $this->_getLocaleFormattedTimestamp($revision['date'], $locale),
            'content' => $revisionHtmlContent
        ];
    }

    private function _compareRevisions($revision1Timestamp, $revision1Content, $revision2Timestamp, $revision2Content)
    {
        /*
         * Renderer class name:
         *   Text renderers: Context, JsonText, Unified
         *   HTML renderers: Combined, Inline, JsonHtml, SideBySide
         */
        $rendererName = 'SideBySide';

        /*
         * Differ options
         */
        $differOptions = [
            // show how many neighbor lines
            // Differ::CONTEXT_ALL can be used to show the whole file
            'context' => 0,
            // ignore case difference
            'ignoreCase' => false,
            // ignore whitespace difference
            'ignoreWhitespace' => true,
        ];

        /*
         * Renderer class options
         */
        $rendererOptions = [
            // how detailed the rendered HTML in-line diff is? (none, line, word, char)
            'detailLevel' => 'char',
            // renderer language: eng, cht, chs, jpn, ...
            // or an array which has the same keys with a language file
            'language' => [
                'old_version' => $revision1Timestamp,
                'new_version' => $revision2Timestamp
            ],
            // show line numbers in HTML renderers
            'lineNumbers' => false,
            // show a separator between different diff hunks in HTML renderers
            'separateBlock' => true,
            // show the (table) header
            'showHeader' => true,
            // the frontend HTML could use CSS "white-space: pre;" to visualize consecutive whitespaces
            // but if you want to visualize them in the backend with "&nbsp;", you can set this to true
            'spacesToNbsp' => false,
            // HTML renderer tab width (negative = do not convert into spaces)
            'tabSize' => 4,
            // this option is currently only for the Combined renderer.
            // it determines whether a replace-type block should be merged or not
            // depending on the content changed ratio, which values between 0 and 1.
            'mergeThreshold' => 0.8,
            // this option is currently only for the Unified and the Context renderers.
            // RendererConstant::CLI_COLOR_AUTO = colorize the output if possible (default)
            // RendererConstant::CLI_COLOR_ENABLE = force to colorize the output
            // RendererConstant::CLI_COLOR_DISABLE = force not to colorize the output
            'cliColorization' => RendererConstant::CLI_COLOR_AUTO,
            // this option is currently only for the Json renderer.
            // internally, ops (tags) are all int type but this is not good for human reading.
            // set this to "true" to convert them into string form before outputting.
            'outputTagAsString' => false,
            // this option is currently only for the Json renderer.
            // it controls how the output JSON is formatted.
            // see available options on https://www.php.net/manual/en/function.json-encode.php
            'jsonEncodeFlags' => \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            // this option is currently effective when the "detailLevel" is "word"
            // characters listed in this array can be used to make diff segments into a whole
            // for example, making "<del>good</del>-<del>looking</del>" into "<del>good-looking</del>"
            // this should bring better readability but set this to empty array if you do not want it
            'wordGlues' => [' ', '-'],
            // change this value to a string as the returned diff if the two input strings are identical
            'resultForIdenticals' => null,
            // extra HTML classes added to the DOM of the diff container
            'wrapperClasses' => ['diff-wrapper'],
        ];

        $differ = new Differ($revision1Content, $revision2Content, $differOptions);
        $renderer = RendererFactory::make($rendererName, $rendererOptions);
        return html_entity_decode($renderer->render($differ));
    }
}
