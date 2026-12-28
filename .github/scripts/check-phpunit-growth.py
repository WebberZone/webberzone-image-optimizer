#!/usr/bin/env python3
"""Review added PHPUnit code before a commit or pull request."""
import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
from pathlib import Path

TEST_PATHS = ('phpunit/', 'tests/')
APPROVAL_LABEL = 'phpunit-exception'


def git(*args):
    return subprocess.check_output(['git', *args])


def is_test_php(path):
    return path.endswith('.php') and path.startswith(TEST_PATHS)


def changes(diff_args):
    raw = git('diff', '--numstat', '-z', '--find-renames', '--no-ext-diff', '--no-textconv', *diff_args, '--', *TEST_PATHS)
    fields = iter(raw.split(b'\0'))
    for field in fields:
        if not field:
            continue
        added, removed, path = field.split(b'\t', 2)
        if not path:  # A rename/copy has separate NUL-delimited old and new paths.
            old, path = next(fields), next(fields)
        else:
            old = path
        old, path = os.fsdecode(old), os.fsdecode(path)
        if is_test_php(old) or is_test_php(path):
            yield added, removed, old, path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--staged', action='store_true', help='Inspect the staged commit.')
    mode.add_argument('--base', help='Compare merge base of this revision with --head.')
    parser.add_argument('--head', default='HEAD')
    parser.add_argument('--approval', help='Exact fingerprint approved by the maintainer.')
    parser.add_argument('--github-event', type=Path, help='Validate PR approval metadata.')
    parser.add_argument('--github-comments', type=Path, help='Paginated GitHub PR comments.')
    parser.add_argument('--maintainer', help='GitHub login authorized to approve additions.')
    args = parser.parse_args()
    if args.staged:
        diff_args = ['--cached']
    else:
        base = git('merge-base', args.base, args.head).decode().strip()
        diff_args = [base, args.head]

    flagged = []
    for added, removed, old, path in changes(diff_args):
        name = repr(path) if old == path else f'{old!r} -> {path!r}'
        print(f'PHPUnit: +{added.decode()} -{removed.decode()} {name}')
        if added == b'-' or added != b'0':
            flagged.append(path)
    if not flagged:
        print('PASS: no PHPUnit PHP lines added (deletions and unchanged moves allowed).')
        return 0

    patch = git('diff', '--binary', '--full-index', '--no-ext-diff', '--no-textconv',
                '--no-color', '--find-renames', *diff_args, '--', *TEST_PATHS)
    fingerprint = hashlib.sha256(patch).hexdigest()
    print(f'PHPUnit approval fingerprint: {fingerprint}')
    approved = args.approval == fingerprint
    if args.github_event:
        pr = json.loads(args.github_event.read_text())['pull_request']
        labels = {label['name'] for label in pr.get('labels', [])}
        body = pr.get('body') or ''
        comments = (
            [comment for page in json.loads(args.github_comments.read_text()) for comment in page]
            if args.github_comments and args.github_comments.is_file() else []
        )
        approved = (
            APPROVAL_LABEL in labels
            and re.search(r'^PHPUnit-justification: \S.+$', body, re.M)
            and any(
                args.maintainer
                and comment['user']['login'] == args.maintainer
                and comment['body'].strip() == f'PHPUnit-approved: {fingerprint}'
                for comment in comments
            )
        )
    if approved:
        print('PASS: exact PHPUnit change has an explicit approval exception.')
        return 0

    print('BLOCKED: PHPUnit additions or replacements require maintainer approval.')
    print('Explain the reproduced regression, existing coverage gap, and why this test is needed.')
    print('Local: WZ_PHPUNIT_APPROVAL=<approved fingerprint> git commit ...')
    print('PR: include PHPUnit-justification: ... in the PR description.')
    print('The maintainer comments PHPUnit-approved: <fingerprint>, then applies')
    print(f'the {APPROVAL_LABEL} label to run the approval check.')
    return 1


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (subprocess.CalledProcessError, ValueError, KeyError, StopIteration, OSError) as exc:
        print(f'PHPUnit gate could not inspect the diff: {exc}', file=sys.stderr)
        sys.exit(2)
