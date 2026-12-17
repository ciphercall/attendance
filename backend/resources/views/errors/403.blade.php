@extends('errors.minimal')

@section('code', '403')
@section('title', 'Access denied')
@section('heading', 'You do not have access to this page')
@section('message', 'Your role does not include the permission required for this screen. Ask an administrator to grant access, or return to a page you can use.')
