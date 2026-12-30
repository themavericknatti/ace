'use strict';

const vscode = require('vscode');

async function showDocument(uri) {
  const document = await vscode.workspace.openTextDocument(uri);
  await vscode.window.showTextDocument(document, { preview: false });
}

async function openBundledDocument(context, fileName) {
  const uri = vscode.Uri.joinPath(context.extensionUri, 'docs', fileName);

  try {
    await showDocument(uri);
  } catch (error) {
    vscode.window.showErrorMessage(`Ace documentation could not be opened: ${error.message}`);
  }
}

async function openViewTemplate() {
  const files = await vscode.workspace.findFiles('views/**/*.{php,ace}');

  if (files.length === 0) {
    vscode.window.showInformationMessage('No Ace view templates were found under views/.');
    return;
  }

  const selected = await vscode.window.showQuickPick(
    files.map((uri) => ({
      label: vscode.workspace.asRelativePath(uri, false),
      uri,
    })),
    { placeHolder: 'Select an Ace view template to open' },
  );

  if (selected) {
    await showDocument(selected.uri);
  }
}

async function revealViewsFolder() {
  const folders = [];

  for (const workspaceFolder of vscode.workspace.workspaceFolders ?? []) {
    const uri = vscode.Uri.joinPath(workspaceFolder.uri, 'views');

    try {
      const stat = await vscode.workspace.fs.stat(uri);
      if (stat.type & vscode.FileType.Directory) {
        folders.push({
          label: vscode.workspace.asRelativePath(uri, false),
          uri,
        });
      }
    } catch {
      // A workspace may not have a views directory.
    }
  }

  if (folders.length === 0) {
    vscode.window.showInformationMessage('No views/ folder was found in the current workspace.');
    return;
  }

  const selected = folders.length === 1
    ? folders[0]
    : await vscode.window.showQuickPick(folders, { placeHolder: 'Select a views/ folder' });

  if (selected) {
    await vscode.commands.executeCommand('revealInExplorer', selected.uri);
  }
}

function activate(context) {
  context.subscriptions.push(
    vscode.commands.registerCommand('ace.openGuide', () => openBundledDocument(context, 'GUIDE.md')),
    vscode.commands.registerCommand('ace.openReadme', () => openBundledDocument(context, 'README.md')),
    vscode.commands.registerCommand('ace.openViewTemplate', openViewTemplate),
    vscode.commands.registerCommand('ace.openViewsFolder', revealViewsFolder),
  );
}

function deactivate() {}

module.exports = { activate, deactivate };